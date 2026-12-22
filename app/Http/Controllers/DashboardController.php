<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\Booking;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\Bill;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    public function index(): Response
    {
        // 1. Actual Receivables & Customer Due List (Opening Balance + Invoices - Payments)
        $customers = Contact::active()
            ->whereIn('type', ['CUSTOMER', 'BOTH'])
            ->orderBy('name')
            ->get();

        $customerDues = $customers->map(function ($c) {
            $totalInvoiced = (float) $c->invoices()->whereNotIn('status', ['DRAFT', 'VOID'])->sum('total_amount');
            $totalReceived = (float) $c->payments()->where('type', 'CUSTOMER_PAYMENT')->sum('amount');
            $ob = (float) ($c->opening_balance ?? 0);
            $obType = strtoupper($c->opening_balance_type ?: 'TO_RECEIVE');
            $obContribution = ($obType === 'TO_PAY') ? -$ob : $ob;
            $dueAmount = round($obContribution + $totalInvoiced - $totalReceived, 2);

            return [
                'id'              => $c->id,
                'name'            => $c->name,
                'phone'           => $c->phone ?: $c->whatsapp_number,
                'opening_balance' => round($obContribution, 2),
                'total_invoiced'  => round($totalInvoiced, 2),
                'total_received'  => round($totalReceived, 2),
                'due_amount'      => $dueAmount,
            ];
        })
        ->filter(fn($c) => $c['due_amount'] > 0.001)
        ->sortByDesc('due_amount')
        ->values();

        $totalReceivables = round((float) $customerDues->sum('due_amount'), 2);

        // Invoice status breakdown (using actual payment_allocations)
        $activeInvoices = Invoice::with('allocations')
            ->whereNotIn('status', ['DRAFT', 'VOID'])
            ->get();

        $unpaidInvoicesCount = 0;
        $unpaidInvoicesAmount = 0.0;
        $partiallyPaidInvoicesCount = 0;
        $partiallyPaidInvoicesAmount = 0.0;
        $overdueInvoicesCount = 0;
        $overdueInvoicesAmount = 0.0;
        $today = now()->toDateString();

        foreach ($activeInvoices as $inv) {
            $total = round((float) $inv->total_amount, 2);
            $paid = round((float) $inv->allocations->sum('amount'), 2);
            $due = round(max(0, $total - $paid), 2);
            if ($due <= 0.001) {
                continue;
            }
            if ($paid > 0.001) {
                $partiallyPaidInvoicesCount++;
                $partiallyPaidInvoicesAmount = round($partiallyPaidInvoicesAmount + $due, 2);
            } else {
                $unpaidInvoicesCount++;
                $unpaidInvoicesAmount = round($unpaidInvoicesAmount + $due, 2);
            }
            if ($inv->due_date && $inv->due_date->toDateString() < $today) {
                $overdueInvoicesCount++;
                $overdueInvoicesAmount = round($overdueInvoicesAmount + $due, 2);
            }
        }

        // 2. Actual Payables (Opening Balance + Bills - Vendor Payments)
        $vendors = Contact::active()
            ->where('type', 'VENDOR')
            ->orderBy('name')
            ->get();

        $totalPayables = round((float) $vendors->sum(function ($v) {
            $totalBilled = (float) $v->bills()->whereNotIn('status', ['VOID'])->sum('total_amount');
            $totalPaid = (float) $v->payments()->where('type', 'VENDOR_PAYMENT')->sum('amount');
            $ob = (float) ($v->opening_balance ?? 0);
            $obType = strtoupper($v->opening_balance_type ?: 'TO_PAY');
            $obContribution = ($obType === 'TO_RECEIVE') ? -$ob : $ob;
            return max(0, round($obContribution + $totalBilled - $totalPaid, 2));
        }), 2);

        // Bill status breakdown (using actual vendor payments)
        $activeBills = Bill::with('payments')
            ->whereNotIn('status', ['VOID'])
            ->get();

        $unpaidBillsCount = 0;
        $unpaidBillsAmount = 0.0;
        $partiallyPaidBillsCount = 0;
        $partiallyPaidBillsAmount = 0.0;
        $overdueBillsCount = 0;
        $overdueBillsAmount = 0.0;

        foreach ($activeBills as $b) {
            $total = round((float) $b->total_amount, 2);
            $paid = round((float) $b->payments->sum('amount'), 2);
            $due = round(max(0, $total - $paid), 2);
            if ($due <= 0.001) {
                continue;
            }
            if ($paid > 0.001) {
                $partiallyPaidBillsCount++;
                $partiallyPaidBillsAmount = round($partiallyPaidBillsAmount + $due, 2);
            } else {
                $unpaidBillsCount++;
                $unpaidBillsAmount = round($unpaidBillsAmount + $due, 2);
            }
            if ($b->due_date && $b->due_date->toDateString() < $today) {
                $overdueBillsCount++;
                $overdueBillsAmount = round($overdueBillsAmount + $due, 2);
            }
        }

        $dueInvoices = Invoice::with(['contact', 'allocations'])
            ->whereNotIn('status', ['DRAFT', 'VOID'])
            ->orderBy('due_date')
            ->get()
            ->map(function ($inv) {
                $paid = round((float) $inv->allocations->sum('amount'), 2);
                $inv->paid_amount = min($paid, round((float) $inv->total_amount, 2));
                return $inv;
            })
            ->filter(fn($inv) => ((float) $inv->total_amount - (float) $inv->paid_amount) > 0.001)
            ->take(5)
            ->values();

        $dueBills = Bill::with(['contact', 'payments'])
            ->whereNotIn('status', ['VOID'])
            ->orderBy('due_date')
            ->get()
            ->map(function ($b) {
                $paid = round((float) $b->payments->sum('amount'), 2);
                $b->paid_amount = min($paid, round((float) $b->total_amount, 2));
                return $b;
            })
            ->filter(fn($b) => ((float) $b->total_amount - (float) $b->paid_amount) > 0.001)
            ->take(5)
            ->values();

        $recentBookings = Booking::with(['contact', 'lineItems.item'])->latest()->take(5)->get();

        return Inertia::render('Dashboard', [
            'receivables' => [
                'total'                 => $totalReceivables,
                'unpaid_count'          => $unpaidInvoicesCount,
                'unpaid_amount'         => $unpaidInvoicesAmount,
                'partially_paid_count'  => $partiallyPaidInvoicesCount,
                'partially_paid_amount' => $partiallyPaidInvoicesAmount,
                'overdue_count'         => $overdueInvoicesCount,
                'overdue_amount'        => $overdueInvoicesAmount,
                'due_invoices'          => $dueInvoices,
            ],
            'payables' => [
                'total'                 => $totalPayables,
                'unpaid_count'          => $unpaidBillsCount,
                'unpaid_amount'         => $unpaidBillsAmount,
                'partially_paid_count'  => $partiallyPaidBillsCount,
                'partially_paid_amount' => $partiallyPaidBillsAmount,
                'overdue_count'         => $overdueBillsCount,
                'overdue_amount'        => $overdueBillsAmount,
                'due_bills'             => $dueBills,
            ],
            'customerDues'   => $customerDues,
            'recentBookings' => $recentBookings,
        ]);
    }
}
