<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (! Schema::hasTable('payments') || ! Schema::hasTable('invoices') || ! Schema::hasTable('bills')) {
            return;
        }

        // 1. Backfill missing payment_allocations for existing invoice-linked customer payments
        if (Schema::hasTable('payment_allocations')) {
            $linkedPayments = DB::table('payments')
                ->where('type', 'CUSTOMER_PAYMENT')
                ->whereNotNull('invoice_id')
                ->get();

            foreach ($linkedPayments as $pay) {
                $invoice = DB::table('invoices')->where('id', $pay->invoice_id)->first();
                if (! $invoice) {
                    continue;
                }
                $exists = DB::table('payment_allocations')
                    ->where('payment_id', $pay->id)
                    ->where('invoice_id', $pay->invoice_id)
                    ->exists();
                if (! $exists) {
                    $otherAlloc = (float) DB::table('payment_allocations')
                        ->where('invoice_id', $pay->invoice_id)
                        ->sum('amount');
                    $maxAllowed = max(0, round((float) $invoice->total_amount - $otherAlloc, 2));
                    $allocAmt = min(round((float) $pay->amount, 2), $maxAllowed);
                    if ($allocAmt > 0.001) {
                        DB::table('payment_allocations')->insert([
                            'payment_id' => $pay->id,
                            'invoice_id' => $pay->invoice_id,
                            'amount'     => $allocAmt,
                            'created_at' => $pay->created_at ?? now(),
                            'updated_at' => $pay->updated_at ?? now(),
                        ]);
                    }
                }
            }
        }

        // 2. Sync invoice.paid_amount and status from payment_allocations ONLY for invoices that actually have allocations,
        //    and backfill missing legacy payment receipts for invoices falsely marked PAID / paid_amount > 0 without any payment.
        $cashAccountId = DB::table('accounts')->where('code', '1000')->value('id')
            ?? DB::table('accounts')->where('type', 'ASSET')->value('id');

        if ($cashAccountId && Schema::hasTable('payment_allocations')) {
            $invoices = DB::table('invoices')
                ->whereNotIn('status', ['DRAFT', 'VOID'])
                ->get();

            foreach ($invoices as $inv) {
                $allocSum = round((float) DB::table('payment_allocations')->where('invoice_id', $inv->id)->sum('amount'), 2);
                $paidCol  = round((float) ($inv->paid_amount ?? 0), 2);
                $total    = round((float) $inv->total_amount, 2);

                // Case A: Invoice has paid_amount > allocSum because of legacy markAsPaid() or missing deposit payment
                $missingAmt = round($paidCol - $allocSum, 2);
                if ($missingAmt > 0.01 && $total > 0) {
                    // Check if contact already has unallocated CUSTOMER_PAYMENT covering it
                    $unallocatedPay = DB::table('payments')
                        ->where('type', 'CUSTOMER_PAYMENT')
                        ->where('contact_id', $inv->contact_id)
                        ->get()
                        ->first(function ($p) {
                            $used = (float) DB::table('payment_allocations')->where('payment_id', $p->id)->sum('amount');
                            return ((float) $p->amount - $used) > 0.01;
                        });

                    if ($unallocatedPay) {
                        $used = (float) DB::table('payment_allocations')->where('payment_id', $unallocatedPay->id)->sum('amount');
                        $avail = round((float) $unallocatedPay->amount - $used, 2);
                        $attach = min($avail, $missingAmt);
                        if ($attach > 0.01) {
                            $existsPair = DB::table('payment_allocations')
                                ->where('payment_id', $unallocatedPay->id)
                                ->where('invoice_id', $inv->id)
                                ->exists();
                            if (! $existsPair) {
                                DB::table('payment_allocations')->insert([
                                    'payment_id' => $unallocatedPay->id,
                                    'invoice_id' => $inv->id,
                                    'amount'     => $attach,
                                    'created_at' => now(),
                                    'updated_at' => now(),
                                ]);
                            }
                            $allocSum = round((float) DB::table('payment_allocations')->where('invoice_id', $inv->id)->sum('amount'), 2);
                        }
                    }
                }

                // Keep invoice.paid_amount consistent with real allocations when allocations exist
                if ($allocSum > 0.001) {
                    $newStatus = ($allocSum >= $total && $total > 0) ? 'PAID' : 'PARTIALLY_PAID';
                    DB::table('invoices')->where('id', $inv->id)->update([
                        'paid_amount' => min($allocSum, $total),
                        'status'      => $newStatus,
                    ]);
                }
            }
        }

        // 3. Recompute contact current_balance for all contacts
        $contacts = DB::table('contacts')->get();
        foreach ($contacts as $c) {
            $ob = (float) ($c->opening_balance ?? 0);
            $obType = strtoupper($c->opening_balance_type ?: ($c->type === 'VENDOR' ? 'TO_PAY' : 'TO_RECEIVE'));

            if ($c->type === 'VENDOR') {
                $obContribution = ($obType === 'TO_PAY') ? $ob : -$ob;
                $totalBilled = (float) DB::table('bills')->where('contact_id', $c->id)->whereNotIn('status', ['VOID'])->sum('total_amount');
                $totalPaid = (float) DB::table('payments')->where('contact_id', $c->id)->where('type', 'VENDOR_PAYMENT')->sum('amount');
                $bal = round($obContribution + $totalBilled - $totalPaid, 2);
            } else {
                $obContribution = ($obType === 'TO_RECEIVE') ? $ob : -$ob;
                $totalInvoiced = (float) DB::table('invoices')->where('contact_id', $c->id)->whereNotIn('status', ['DRAFT', 'VOID'])->sum('total_amount');
                $totalReceived = (float) DB::table('payments')->where('contact_id', $c->id)->where('type', 'CUSTOMER_PAYMENT')->sum('amount');
                $bal = round($obContribution + $totalInvoiced - $totalReceived, 2);
            }

            DB::table('contacts')->where('id', $c->id)->update(['current_balance' => $bal]);
        }
    }

    public function down(): void
    {
        // Data repair migration; no destructive rollback.
    }
};
