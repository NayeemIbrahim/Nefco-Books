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
        // 1. Actual Customer Balances (Opening Balance + Invoices - Payments Received)
        $customers = Contact::active()
            ->whereIn('type', ['CUSTOMER', 'BOTH'])
            ->orderBy('name')
            ->get();

        $customerOpeningTotal = 0.0;
        $customerDues = $customers->map(function ($c) use (&$customerOpeningTotal) {
            $totalInvoiced = round((float) $c->invoices()->whereNotIn('status', ['DRAFT', 'VOID'])->sum('total_amount'), 2);
            $totalReceived = round((float) $c->payments()->where('type', 'CUSTOMER_PAYMENT')->sum('amount'), 2);
            $ob = round((float) ($c->opening_balance ?? 0), 2);
            $obType = strtoupper($c->opening_balance_type ?: 'TO_RECEIVE');
            $obContribution = ($obType === 'TO_PAY') ? -$ob : $ob;
            $customerOpeningTotal = round($customerOpeningTotal + $obContribution, 2);
            $dueAmount = round($obContribution + $totalInvoiced - $totalReceived, 2);

            return [
                'id'              => $c->id,
                'name'            => $c->name,
                'phone'           => $c->phone ?: $c->whatsapp_number,
                'opening_balance' => round($obContribution, 2),
                'total_invoiced'  => $totalInvoiced,
                'total_received'  => $totalReceived,
                'due_amount'      => $dueAmount,
            ];
        })
        ->filter(fn($c) => $c['due_amount'] > 0.001)
        ->sortByDesc('due_amount')
        ->values();

        $netCustomerDueTotal = round((float) $customerDues->sum('due_amount'), 2);

        // Invoice status breakdown (excludes PAID, DRAFT, VOID — matches Unpaid & Due Invoices card)
        $activeInvoices = Invoice::with(['contact', 'allocations'])
            ->whereNotIn('status', ['PAID', 'DRAFT', 'VOID'])
            ->orderBy('due_date')
            ->get();

        $unpaidInvoicesCount = 0;
        $unpaidInvoicesAmount = 0.0;
        $partiallyPaidInvoicesCount = 0;
        $partiallyPaidInvoicesAmount = 0.0;
        $overdueInvoicesCount = 0;
        $overdueInvoicesAmount = 0.0;
        $dueInvoices = collect();
        $today = now()->toDateString();

        foreach ($activeInvoices as $inv) {
            $total = round((float) $inv->total_amount, 2);
            $allocPaid = round((float) $inv->allocations->sum('amount'), 2);
            $paidCol = round((float) ($inv->paid_amount ?? 0), 2);
            $effectivePaid = max($allocPaid, $paidCol);
            $due = round(max(0, $total - $effectivePaid), 2);
            if ($due <= 0.001) {
                continue;
            }
            $inv->paid_amount = min($effectivePaid, $total);
            if ($effectivePaid > 0.001) {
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
            if ($dueInvoices->count() < 5) {
                $dueInvoices->push($inv);
            }
        }

        // Card Total = exact sum of Unpaid + Partially Paid invoices
        $totalReceivables = round($unpaidInvoicesAmount + $partiallyPaidInvoicesAmount, 2);

        // 2. Actual Vendor Opening Balances & Bill status breakdown (excludes PAID, VOID)
        $vendors = Contact::active()
            ->whereIn('type', ['VENDOR', 'BOTH'])
            ->orderBy('name')
            ->get();

        $vendorOpeningTotal = 0.0;
        $netVendorPayableTotal = round((float) $vendors->sum(function ($v) use (&$vendorOpeningTotal) {
            $totalBilled = round((float) $v->bills()->whereNotIn('status', ['VOID'])->sum('total_amount'), 2);
            $totalPaid = round((float) $v->payments()->where('type', 'VENDOR_PAYMENT')->sum('amount'), 2);
            $ob = round((float) ($v->opening_balance ?? 0), 2);
            $obType = strtoupper($v->opening_balance_type ?: 'TO_PAY');
            $obContribution = ($obType === 'TO_RECEIVE') ? -$ob : $ob;
            $vendorOpeningTotal = round($vendorOpeningTotal + $obContribution, 2);
            return max(0, round($obContribution + $totalBilled - $totalPaid, 2));
        }), 2);

        // Bill status breakdown (excludes PAID, VOID — matches Unpaid & Due Bills card)
        $activeBills = Bill::with(['contact', 'payments'])
            ->whereNotIn('status', ['PAID', 'VOID'])
            ->orderBy('due_date')
            ->get();

        $unpaidBillsCount = 0;
        $unpaidBillsAmount = 0.0;
        $partiallyPaidBillsCount = 0;
        $partiallyPaidBillsAmount = 0.0;
        $overdueBillsCount = 0;
        $overdueBillsAmount = 0.0;
        $dueBills = collect();

        foreach ($activeBills as $b) {
            $total = round((float) $b->total_amount, 2);
            $paySum = round((float) $b->payments->sum('amount'), 2);
            $paidCol = round((float) ($b->paid_amount ?? 0), 2);
            $effectivePaid = max($paySum, $paidCol);
            $due = round(max(0, $total - $effectivePaid), 2);
            if ($due <= 0.001) {
                continue;
            }
            $b->paid_amount = min($effectivePaid, $total);
            if ($effectivePaid > 0.001) {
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
            if ($dueBills->count() < 5) {
                $dueBills->push($b);
            }
        }

        // Card Total = exact sum of Unpaid + Partially Paid bills
        $totalPayables = round($unpaidBillsAmount + $partiallyPaidBillsAmount, 2);

        $recentBookings = Booking::with(['contact', 'lineItems.item'])->latest()->take(5)->get();

        return Inertia::render('Dashboard', [
            'receivables' => [
                'total'                 => $totalReceivables,
                'opening_balance_total' => $customerOpeningTotal,
                'net_total'             => $netCustomerDueTotal,
                'unpaid_count'          => $unpaidInvoicesCount,
                'unpaid_amount'         => $unpaidInvoicesAmount,
                'partially_paid_count'  => $partiallyPaidInvoicesCount,
                'partially_paid_amount' => $partiallyPaidInvoicesAmount,
                'overdue_count'         => $overdueInvoicesCount,
                'overdue_amount'        => $overdueInvoicesAmount,
                'due_invoices'          => $dueInvoices->values(),
            ],
            'payables' => [
                'total'                 => $totalPayables,
                'opening_balance_total' => $vendorOpeningTotal,
                'net_total'             => $netVendorPayableTotal,
                'unpaid_count'          => $unpaidBillsCount,
                'unpaid_amount'         => $unpaidBillsAmount,
                'partially_paid_count'  => $partiallyPaidBillsCount,
                'partially_paid_amount' => $partiallyPaidBillsAmount,
                'overdue_count'         => $overdueBillsCount,
                'overdue_amount'        => $overdueBillsAmount,
                'due_bills'             => $dueBills->values(),
            ],
            'customerDues'   => $customerDues,
            'recentBookings' => $recentBookings,
        ]);
    }
}
