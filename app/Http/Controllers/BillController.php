<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\Bill;
use App\Models\Contact;
use App\Models\Item;
use App\Models\Payment;
use App\Services\AccountingService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class BillController extends Controller
{
    public function __construct(protected AccountingService $accountingService)
    {
    }

    public function index(Request $request): Response
    {
        $query = Bill::with(['contact', 'lineItems', 'payments.account']);

        if ($search = $request->input('search')) {
            $query->where(function ($q) use ($search) {
                $q->where('bill_number', 'like', "%{$search}%")
                  ->orWhere('notes', 'like', "%{$search}%")
                  ->orWhereHas('contact', fn($c) => $c->where('name', 'like', "%{$search}%"));
            });
        }

        if ($status = $request->input('status')) {
            $normStatus = strtoupper(str_replace(' ', '_', $status));
            if ($normStatus === 'UNPAID') {
                $query->whereNotIn('status', ['PAID', 'PARTIALLY_PAID', 'VOID'])
                      ->where(function ($q) {
                          $q->where('paid_amount', '<=', 0)
                            ->orWhereNull('paid_amount');
                      });
            } elseif ($normStatus === 'PARTIALLY_PAID') {
                $query->whereNotIn('status', ['PAID', 'VOID'])
                      ->where(function ($q) {
                          $q->where('status', 'PARTIALLY_PAID')
                            ->orWhere(function ($sub) {
                                $sub->where('paid_amount', '>', 0)
                                    ->whereColumn('paid_amount', '<', 'total_amount');
                            });
                      });
            } elseif ($normStatus === 'PAID') {
                $query->where(function ($q) {
                    $q->where('status', 'PAID')
                      ->orWhere(function ($sub) {
                          $sub->where('total_amount', '>', 0)
                              ->whereColumn('paid_amount', '>=', 'total_amount');
                      });
                });
            } elseif ($normStatus === 'OVERDUE') {
                $query->whereNotIn('status', ['PAID', 'VOID'])
                      ->where(function ($q) {
                          $q->where('status', 'OVERDUE')
                            ->orWhere(function ($sub) {
                                $sub->whereDate('due_date', '<', now()->toDateString())
                                    ->where(function ($p) {
                                        $p->whereColumn('paid_amount', '<', 'total_amount')
                                          ->orWhereNull('paid_amount');
                                    });
                            });
                      });
            } elseif ($normStatus !== 'ALL') {
                $query->where('status', $status);
            }
        }

        $bills = $query->latest()->paginate(15)->withQueryString();
        $bills->getCollection()->transform(function ($bill) {
            if ($bill->contact_id) {
                $otherDue = (float)Bill::where('contact_id', $bill->contact_id)
                    ->where('id', '!=', $bill->id)
                    ->whereNotIn('status', ['VOID'])
                    ->selectRaw('COALESCE(SUM(total_amount - COALESCE(paid_amount, 0)), 0) as due')
                    ->value('due');

                $ob = (float)($bill->contact->opening_balance ?? 0);
                $obType = strtoupper($bill->contact->opening_balance_type ?: 'TO_PAY');
                $obDue = ($obType === 'TO_PAY') ? $ob : -$ob;

                $bill->previous_due = round(max(0, $otherDue + $obDue), 2);
            } else {
                $bill->previous_due = 0.00;
            }
            return $bill;
        });

        return Inertia::render('Bills/Index', [
            'bills'   => $bills,
            'vendors' => Contact::active()->whereIn('type', ['VENDOR', 'BOTH'])->get(['id', 'name', 'phone', 'whatsapp_number']),
            'items'   => Item::all(),
            'deposit_accounts' => Account::whereIn('code', ['1000', '1010', '1020'])->get(['id', 'name', 'code']),
            'filters' => $request->only(['search', 'status']),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'contact_name'    => 'required|string|max:255',
            'whatsapp_number' => 'nullable|string|max:50',
            'bill_date'       => 'required|date',
            'due_date'        => 'nullable|date',
            'notes'           => 'nullable|string',
            'subtotal'        => 'required|numeric|min:0',
            'discount_amount' => 'nullable|numeric|min:0',
            'total_amount'    => 'required|numeric|min:0',
            'deposit_amount'  => 'nullable|numeric|min:0',
            'deposit_account_id' => 'nullable|exists:accounts,id',
            'deposit_payment_method' => 'nullable|string|in:CASH,BANK_TRANSFER,CHEQUE,MOBILE_BANKING',
            'deposit_reference' => 'nullable|string|max:100',
            'line_items'      => 'required|array|min:1',
            'line_items.*.description' => 'required|string',
            'line_items.*.quantity'    => 'required|numeric|min:1',
            'line_items.*.unit_price'  => 'required|numeric|min:0',
            'line_items.*.amount'      => 'required|numeric|min:0',
        ]);

        $vendor = Contact::firstOrCreate(
            ['name' => $validated['contact_name']],
            [
                'type'            => 'VENDOR',
                'currency'        => 'BDT',
                'phone'           => $validated['whatsapp_number'] ?? null,
                'whatsapp_number' => $validated['whatsapp_number'] ?? null,
            ]
        );

        if (! empty($validated['whatsapp_number'])) {
            $vendor->update([
                'phone'           => $validated['whatsapp_number'],
                'whatsapp_number' => $validated['whatsapp_number'],
            ]);
        }

        $initialPayment = (float)($validated['deposit_amount'] ?? 0);
        $totalAmount    = (float)$validated['total_amount'];
        $initialPayment = min($totalAmount, max(0, $initialPayment));

        if ($initialPayment >= $totalAmount && $totalAmount > 0) {
            $status = 'PAID';
        } elseif ($initialPayment > 0) {
            $status = 'PARTIALLY_PAID';
        } else {
            $status = 'UNPAID';
        }

        $billCount = Bill::count();
        do {
            $billCount++;
            $billNumber = 'BIL-2026-' . str_pad($billCount, 4, '0', STR_PAD_LEFT);
        } while (Bill::where('bill_number', $billNumber)->exists());

        $defaultDueDate = date('Y-m-d', strtotime(($validated['bill_date'] ?? now()->toDateString()) . ' +2 days'));

        DB::transaction(function () use ($validated, $vendor, $billNumber, $defaultDueDate, $status, $initialPayment) {
            $bill = Bill::create([
                'bill_number'    => $billNumber,
                'contact_id'     => $vendor->id,
                'issue_date'     => $validated['bill_date'],
                'due_date'       => ! empty($validated['due_date']) ? $validated['due_date'] : $defaultDueDate,
                'status'         => $status,
                'subtotal'       => $validated['subtotal'],
                'tax_amount'     => 0,
                'discount_amount'=> $validated['discount_amount'] ?? 0,
                'total_amount'   => $validated['total_amount'],
                'paid_amount'    => $initialPayment,
                'notes'          => $validated['notes'] ?? null,
            ]);

            foreach ($validated['line_items'] as $item) {
                $itemId = $item['item_id'] ?? null;
                if (! $itemId && ! empty($item['description'])) {
                    $itemId = \App\Models\Item::where('name', $item['description'])->value('id');
                }
                $bill->lineItems()->create([
                    'item_id'     => $itemId,
                    'description' => $item['description'],
                    'quantity'    => $item['quantity'],
                    'unit_price'  => $item['unit_price'],
                    'amount'      => $item['amount'],
                ]);
            }

            // Double-entry posting: Debit 6000 Expenses, Credit 2000 AP
            $this->accountingService->postBill($bill);

            // Record initial vendor payment if paid upfront
            if ($initialPayment > 0) {
                $paymentAccountId = $validated['deposit_account_id']
                    ?? Account::where('code', '1000')->value('id')
                    ?? Account::where('type', 'ASSET')->whereIn('sub_type', ['CASH', 'BANK'])->value('id')
                    ?? Account::where('type', 'ASSET')->value('id');

                $nextSeq = (int)Payment::max('id') + 1;
                do {
                    $payNumber = 'VPAY-' . date('Y') . '-' . str_pad((string)$nextSeq, 4, '0', STR_PAD_LEFT);
                    $nextSeq++;
                } while (Payment::where('payment_number', $payNumber)->exists());

                $payment = Payment::create([
                    'payment_number'   => $payNumber,
                    'type'             => 'VENDOR_PAYMENT',
                    'contact_id'       => $vendor->id,
                    'bill_id'          => $bill->id,
                    'account_id'       => $paymentAccountId,
                    'payment_date'     => $validated['bill_date'],
                    'amount'           => $initialPayment,
                    'payment_method'   => $validated['deposit_payment_method'] ?? 'CASH',
                    'reference_number' => $validated['deposit_reference'] ?? null,
                    'notes'            => "Initial payment on vendor bill #{$billNumber}",
                ]);

                $this->accountingService->postVendorPayment($payment);
            }

            $vendor->syncCurrentBalance();
        });

        return back()->with('success', "Vendor Bill {$billNumber} recorded and posted to general ledger!");
    }

    public function update(Request $request, Bill $bill): RedirectResponse
    {
        $validated = $request->validate([
            'contact_name'    => 'required|string|max:255',
            'whatsapp_number' => 'nullable|string|max:50',
            'bill_date'       => 'required|date',
            'due_date'        => 'nullable|date',
            'notes'           => 'nullable|string',
            'status'          => 'required|in:UNPAID,RECEIVED,PAID,PARTIALLY_PAID,OVERDUE',
            'subtotal'        => 'required|numeric|min:0',
            'discount_amount' => 'nullable|numeric|min:0',
            'total_amount'    => 'required|numeric|min:0',
            'deposit_amount'  => 'nullable|numeric|min:0',
            'deposit_account_id' => 'nullable|exists:accounts,id',
            'deposit_payment_method' => 'nullable|string|in:CASH,BANK_TRANSFER,CHEQUE,MOBILE_BANKING',
            'deposit_reference' => 'nullable|string|max:100',
            'line_items'      => 'required|array|min:1',
            'line_items.*.description' => 'required|string',
            'line_items.*.quantity'    => 'required|numeric|min:1',
            'line_items.*.unit_price'  => 'required|numeric|min:0',
            'line_items.*.amount'      => 'required|numeric|min:0',
        ]);

        $vendor = Contact::firstOrCreate(
            ['name' => $validated['contact_name']],
            [
                'type'            => 'VENDOR',
                'currency'        => 'BDT',
                'phone'           => $validated['whatsapp_number'] ?? null,
                'whatsapp_number' => $validated['whatsapp_number'] ?? null,
            ]
        );

        $defaultDueDate = date('Y-m-d', strtotime(($validated['bill_date'] ?? now()->toDateString()) . ' +2 days'));

        DB::transaction(function () use ($validated, $vendor, $bill, $defaultDueDate) {
            // Recompute actual allocated payments for this bill so status cannot be falsely marked PAID
            $actualPaid = round((float) Payment::where('bill_id', $bill->id)->sum('amount'), 2);
            $totalAmount = round((float) $validated['total_amount'], 2);

            if ($actualPaid >= $totalAmount && $totalAmount > 0) {
                $derivedStatus = 'PAID';
            } elseif ($actualPaid > 0) {
                $derivedStatus = 'PARTIALLY_PAID';
            } else {
                $derivedStatus = $validated['status'] === 'PAID' ? 'UNPAID' : $validated['status'];
            }

            $billData = [
                'contact_id'      => $vendor->id,
                'issue_date'      => $validated['bill_date'],
                'due_date'        => ! empty($validated['due_date']) ? $validated['due_date'] : $defaultDueDate,
                'status'          => $derivedStatus,
                'subtotal'        => $validated['subtotal'],
                'tax_amount'      => 0,
                'discount_amount' => $validated['discount_amount'] ?? 0,
                'total_amount'    => $totalAmount,
                'paid_amount'     => min($actualPaid, $totalAmount),
                'notes'           => $validated['notes'] ?? null,
            ];

            $bill->update($billData);

            $bill->lineItems()->delete();

            foreach ($validated['line_items'] as $item) {
                $itemId = $item['item_id'] ?? null;
                if (! $itemId && ! empty($item['description'])) {
                    $itemId = \App\Models\Item::where('name', $item['description'])->value('id');
                }
                $bill->lineItems()->create([
                    'item_id'     => $itemId,
                    'description' => $item['description'],
                    'quantity'    => $item['quantity'],
                    'unit_price'  => $item['unit_price'],
                    'amount'      => $item['amount'],
                ]);
            }

            $vendor->syncCurrentBalance();
        });

        return back()->with('success', "Vendor Bill {$bill->bill_number} updated successfully!");
    }

    public function markAsPaid(Request $request, Bill $bill): RedirectResponse
    {
        if ($bill->status === 'VOID') {
            return back()->with('error', "Cannot record payment on a VOID bill.");
        }

        $payNumber = null;

        DB::transaction(function () use ($request, $bill, &$payNumber) {
            $lockedBill = Bill::lockForUpdate()->findOrFail($bill->id);
            $actualPaid = round((float) Payment::where('bill_id', $lockedBill->id)->sum('amount'), 2);
            $remainingDue = round(max(0, (float) $lockedBill->total_amount - $actualPaid), 2);

            if ($remainingDue <= 0.001) {
                $lockedBill->update([
                    'status'      => 'PAID',
                    'paid_amount' => (float) $lockedBill->total_amount,
                ]);
                $lockedBill->contact?->syncCurrentBalance();
                return;
            }

            $accountId = $request->input('account_id')
                ?? Account::where('code', '1000')->value('id')
                ?? Account::where('type', 'ASSET')->whereIn('sub_type', ['CASH', 'BANK'])->value('id')
                ?? Account::where('type', 'ASSET')->value('id');

            $nextSeq = (int) Payment::max('id') + 1;
            do {
                $payNumber = 'VPAY-' . date('Y') . '-' . str_pad((string) $nextSeq, 4, '0', STR_PAD_LEFT);
                $nextSeq++;
            } while (Payment::where('payment_number', $payNumber)->exists());

            $payment = Payment::create([
                'payment_number'   => $payNumber,
                'type'             => 'VENDOR_PAYMENT',
                'contact_id'       => $lockedBill->contact_id,
                'bill_id'          => $lockedBill->id,
                'account_id'       => $accountId,
                'payment_date'     => $request->input('payment_date') ?: now()->toDateString(),
                'amount'           => $remainingDue,
                'payment_method'   => $request->input('payment_method') ?: 'CASH',
                'reference_number' => $request->input('reference_number'),
                'notes'            => "Full payment made on Vendor Bill #{$lockedBill->bill_number}",
            ]);

            $this->accountingService->postVendorPayment($payment);

            $lockedBill->update([
                'status'      => 'PAID',
                'paid_amount' => (float) $lockedBill->total_amount,
            ]);

            $lockedBill->contact?->syncCurrentBalance();
        });

        if (! $payNumber) {
            return back()->with('info', "Bill {$bill->bill_number} is already marked as PAID.");
        }

        return back()->with('success', "Vendor Payment voucher #{$payNumber} generated and Bill {$bill->bill_number} marked as PAID!");
    }
}
