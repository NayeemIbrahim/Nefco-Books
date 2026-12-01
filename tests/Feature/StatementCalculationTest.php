<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Bill;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\User;
use App\Services\ReportService;
use Tests\TestCase;

class StatementCalculationTest extends TestCase
{
    protected User $user;
    protected Account $cashAccount;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::first() ?? User::create([
            'name'     => 'Statement Tester',
            'email'    => 'stmt_tester@example.com',
            'password' => bcrypt('password'),
            'role'     => 'admin',
            'status'   => 'APPROVED',
        ]);

        $this->cashAccount = Account::where('code', '1000')->first()
            ?? Account::where('type', 'ASSET')->first();
    }

    public function test_vendor_statement_computes_true_balance_even_with_stale_contact_and_bill_status(): void
    {
        $vendor = Contact::create([
            'name'            => 'Vendor Statement Test ' . uniqid(),
            'type'            => 'VENDOR',
            'currency'        => 'BDT',
            'current_balance' => 0, // intentionally stale
        ]);

        // Bill 1: 76,440 (falsely marked PAID with only 52,710 paid)
        $bill1 = Bill::create([
            'bill_number'  => 'BIL-STMT-1-' . uniqid(),
            'contact_id'   => $vendor->id,
            'issue_date'   => '2026-11-01',
            'due_date'     => '2026-11-05',
            'status'       => 'PAID', // intentionally stale/wrong
            'subtotal'     => 76440,
            'total_amount' => 76440,
            'paid_amount'  => 76440,
        ]);

        // Bill 2: 50,000 (paid 50,000)
        $bill2 = Bill::create([
            'bill_number'  => 'BIL-STMT-2-' . uniqid(),
            'contact_id'   => $vendor->id,
            'issue_date'   => '2026-11-10',
            'due_date'     => '2026-11-15',
            'status'       => 'PAID',
            'subtotal'     => 50000,
            'total_amount' => 50000,
            'paid_amount'  => 50000,
        ]);

        Payment::create([
            'payment_number' => 'VPAY-STMT-1-' . uniqid(),
            'type'           => 'VENDOR_PAYMENT',
            'contact_id'     => $vendor->id,
            'bill_id'        => $bill1->id,
            'account_id'     => $this->cashAccount->id,
            'payment_date'   => '2026-11-03',
            'amount'         => 52710,
            'payment_method' => 'CASH',
        ]);

        Payment::create([
            'payment_number' => 'VPAY-STMT-2-' . uniqid(),
            'type'           => 'VENDOR_PAYMENT',
            'contact_id'     => $vendor->id,
            'bill_id'        => $bill2->id,
            'account_id'     => $this->cashAccount->id,
            'payment_date'   => '2026-11-12',
            'amount'         => 50000,
            'payment_method' => 'CASH',
        ]);

        $statement = app(ReportService::class)->getVendorStatement($vendor->id, ['preset' => 'ALL_TIME']);

        // 126,440 - 102,710 = 23,730
        $this->assertEquals(23730.00, $statement['current_balance']);
        $this->assertEquals(23730.00, $statement['closing_balance']);
        $lastEntry = end($statement['entries']);
        $this->assertEquals(23730.00, $lastEntry['running_balance']);

        // Bill 1 must NOT show Status: PAID because only 52,710 of 76,440 was paid
        $bill1Entry = collect($statement['entries'])->firstWhere('reference', $bill1->bill_number);
        $this->assertStringContainsString('PARTIALLY_PAID', $bill1Entry['description']);
        $this->assertStringNotContainsString('(Status: PAID)', $bill1Entry['description']);

        // Bill 2 IS fully paid
        $bill2Entry = collect($statement['entries'])->firstWhere('reference', $bill2->bill_number);
        $this->assertStringContainsString('(Status: PAID)', $bill2Entry['description']);
    }

    public function test_statement_edge_cases_zero_overpayment_empty_and_date_filter(): void
    {
        // 1. Empty ledger
        $emptyVendor = Contact::create([
            'name'     => 'Empty Vendor ' . uniqid(),
            'type'     => 'VENDOR',
            'currency' => 'BDT',
        ]);
        $emptyStmt = app(ReportService::class)->getVendorStatement($emptyVendor->id);
        $this->assertCount(0, $emptyStmt['entries']);
        $this->assertEquals(0.00, $emptyStmt['current_balance']);
        $this->assertEquals(0.00, $emptyStmt['closing_balance']);

        // 2. Overpayment / Advance & Date Filtering
        $advVendor = Contact::create([
            'name'     => 'Advance Vendor ' . uniqid(),
            'type'     => 'VENDOR',
            'currency' => 'BDT',
        ]);
        $bill = Bill::create([
            'bill_number'  => 'BIL-ADV-' . uniqid(),
            'contact_id'   => $advVendor->id,
            'issue_date'   => '2026-10-05',
            'due_date'     => '2026-10-10',
            'status'       => 'UNPAID',
            'subtotal'     => 3000,
            'total_amount' => 3000,
            'paid_amount'  => 0,
        ]);

        $this->actingAs($this->user)->post('/purchases/payments-made', [
            'contact_id'     => $advVendor->id,
            'bill_id'        => $bill->id,
            'account_id'     => $this->cashAccount->id,
            'payment_date'   => '2026-11-05',
            'amount'         => 5000,
            'payment_method' => 'CASH',
        ])->assertSessionHasNoErrors();

        $allTime = app(ReportService::class)->getVendorStatement($advVendor->id, ['preset' => 'ALL_TIME']);
        $this->assertEquals(-2000.00, $allTime['current_balance']);
        $this->assertEquals(-2000.00, $allTime['closing_balance']);

        // Filtered only to November -> only the 5000 payment appears in entries, so closing_balance = -5000 while current_balance = -2000
        $novOnly = app(ReportService::class)->getVendorStatement($advVendor->id, [
            'preset'     => 'CUSTOM',
            'start_date' => '2026-11-01',
            'end_date'   => '2026-11-30',
        ]);
        $this->assertEquals(-5000.00, $novOnly['closing_balance']);
        $this->assertEquals(-2000.00, $novOnly['current_balance']);
    }

    public function test_bill_update_cannot_falsely_mark_paid_without_payments(): void
    {
        $vendor = Contact::create([
            'name'     => 'Guard Vendor ' . uniqid(),
            'type'     => 'VENDOR',
            'currency' => 'BDT',
        ]);
        $bill = Bill::create([
            'bill_number'  => 'BIL-GUARD-' . uniqid(),
            'contact_id'   => $vendor->id,
            'issue_date'   => '2026-11-01',
            'due_date'     => '2026-11-05',
            'status'       => 'UNPAID',
            'subtotal'     => 10000,
            'total_amount' => 10000,
            'paid_amount'  => 0,
        ]);

        $this->actingAs($this->user)->post("/bills/{$bill->id}", [
            'contact_name' => $vendor->name,
            'bill_date'    => '2026-11-01',
            'status'       => 'PAID',
            'subtotal'     => 10000,
            'total_amount' => 10000,
            'line_items'   => [
                ['description' => 'Item A', 'quantity' => 1, 'unit_price' => 10000, 'amount' => 10000],
            ],
        ])->assertSessionHasNoErrors();

        $bill->refresh();
        $this->assertEquals('UNPAID', $bill->status);
        $this->assertEquals(0.00, (float) $bill->paid_amount);
    }
}
