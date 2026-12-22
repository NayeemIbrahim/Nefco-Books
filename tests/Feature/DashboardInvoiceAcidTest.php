<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Bill;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\User;
use App\Services\ReportService;
use Tests\TestCase;

class DashboardInvoiceAcidTest extends TestCase
{
    protected User $user;
    protected Account $cashAccount;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::first() ?? User::create([
            'name'     => 'ACID Tester',
            'email'    => 'acid_tester@example.com',
            'password' => bcrypt('password'),
            'role'     => 'admin',
            'status'   => 'APPROVED',
        ]);

        $this->cashAccount = Account::where('code', '1000')->first()
            ?? Account::where('type', 'ASSET')->first();
    }

    public function test_dashboard_computes_actual_receivables_payables_and_customer_due_list(): void
    {
        $customer = Contact::create([
            'name'                 => 'Dash Cust ' . uniqid(),
            'type'                 => 'CUSTOMER',
            'currency'             => 'BDT',
            'opening_balance'      => 1500,
            'opening_balance_type' => 'TO_RECEIVE',
        ]);

        $vendor = Contact::create([
            'name'                 => 'Dash Vend ' . uniqid(),
            'type'                 => 'VENDOR',
            'currency'             => 'BDT',
            'opening_balance'      => 2000,
            'opening_balance_type' => 'TO_PAY',
        ]);

        $this->actingAs($this->user)->post('/invoices', [
            'contact_id' => $customer->id,
            'issue_date' => '2026-10-01',
            'due_date'   => '2026-10-10',
            'status'     => 'UNPAID',
            'line_items' => [
                ['description' => 'Service A', 'quantity' => 1, 'unit_price' => 3000],
            ],
        ])->assertSessionHasNoErrors();

        Bill::create([
            'bill_number'  => 'BIL-DASH-' . uniqid(),
            'contact_id'   => $vendor->id,
            'issue_date'   => '2026-10-05',
            'due_date'     => '2026-10-15',
            'status'       => 'UNPAID',
            'subtotal'     => 1000,
            'total_amount' => 1000,
            'paid_amount'  => 0,
        ]);

        $response = $this->actingAs($this->user)->get('/');
        $response->assertOk();

        $props = $response->original->getData()['page']['props'];
        $customerDues = collect($props['customerDues']);
        $foundCustomer = $customerDues->firstWhere('id', $customer->id);

        $this->assertNotNull($foundCustomer);
        $this->assertEquals(4500.00, (float) $foundCustomer['due_amount']);
        $this->assertEquals(
            round((float) $customerDues->sum('due_amount'), 2),
            round((float) $props['receivables']['net_total'], 2)
        );
        $this->assertEquals(
            round((float) $props['receivables']['unpaid_amount'] + (float) $props['receivables']['partially_paid_amount'], 2),
            round((float) $props['receivables']['total'], 2)
        );
        $this->assertEquals(
            round((float) $props['payables']['unpaid_amount'] + (float) $props['payables']['partially_paid_amount'], 2),
            round((float) $props['payables']['total'], 2)
        );
        $this->assertGreaterThanOrEqual(3000.00, (float) $props['payables']['net_total']);
    }

    public function test_create_invoice_with_old_date_and_duplicate_number_no_500(): void
    {
        $customer = Contact::create([
            'name'     => 'Old Date Customer ' . uniqid(),
            'type'     => 'CUSTOMER',
            'currency' => 'BDT',
        ]);

        $customNum = 'INV-OLD-' . uniqid();

        // 1. Old date invoice succeeds
        $this->actingAs($this->user)->post('/invoices', [
            'invoice_number' => $customNum,
            'contact_id'     => $customer->id,
            'issue_date'     => '2023-03-15',
            'due_date'       => '2023-03-30',
            'status'         => 'UNPAID',
            'deposit_amount' => 250,
            'deposit_account_id' => $this->cashAccount->id,
            'line_items'     => [
                ['description' => 'Old Item', 'quantity' => 1, 'unit_price' => 1000],
            ],
        ])->assertSessionHasNoErrors();

        $this->assertDatabaseHas('invoices', ['invoice_number' => $customNum]);

        // 2. Duplicate invoice number produces validation error, NOT 500
        $dupResp = $this->actingAs($this->user)->post('/invoices', [
            'invoice_number' => $customNum,
            'contact_id'     => $customer->id,
            'issue_date'     => '2023-04-01',
            'line_items'     => [
                ['description' => 'Dup Item', 'quantity' => 1, 'unit_price' => 500],
            ],
        ]);
        $dupResp->assertSessionHasErrors('invoice_number');

        // 3. Auto-generated invoice with old pre-1970 date clamped safely without 500
        $this->actingAs($this->user)->post('/invoices', [
            'contact_id' => $customer->id,
            'issue_date' => '1965-01-01',
            'line_items' => [
                ['description' => 'Clamped Date Item', 'quantity' => 1, 'unit_price' => 400],
            ],
        ])->assertSessionHasNoErrors();
    }

    public function test_mark_invoice_as_paid_generates_receipt_allocation_journal_and_statement_entry(): void
    {
        $customer = Contact::create([
            'name'     => 'MarkPaid Customer ' . uniqid(),
            'type'     => 'CUSTOMER',
            'currency' => 'BDT',
        ]);

        $this->actingAs($this->user)->post('/invoices', [
            'contact_id' => $customer->id,
            'issue_date' => '2026-11-01',
            'due_date'   => '2026-11-10',
            'status'     => 'UNPAID',
            'line_items' => [
                ['description' => 'Consultancy', 'quantity' => 1, 'unit_price' => 2500],
            ],
        ])->assertSessionHasNoErrors();

        $invoice = Invoice::where('contact_id', $customer->id)->latest('id')->first();
        $cashBefore = (float) $this->cashAccount->fresh()->balance;

        $this->actingAs($this->user)->post("/invoices/{$invoice->id}/mark-paid", [
            'account_id'     => $this->cashAccount->id,
            'payment_method' => 'CASH',
        ])->assertSessionHasNoErrors();

        $invoice->refresh();
        $customer->refresh();
        $this->assertEquals('PAID', $invoice->status);
        $this->assertEquals(2500.00, (float) $invoice->paid_amount);
        $this->assertEquals(0.00, (float) $customer->current_balance);

        // Real Payment receipt created
        $payment = Payment::where('contact_id', $customer->id)->where('type', 'CUSTOMER_PAYMENT')->first();
        $this->assertNotNull($payment);
        $this->assertEquals(2500.00, (float) $payment->amount);

        // Allocation created
        $this->assertDatabaseHas('payment_allocations', [
            'payment_id' => $payment->id,
            'invoice_id' => $invoice->id,
            'amount'     => 2500.00,
        ]);

        // Balanced Journal Entry created & Cash increased
        $entry = JournalEntry::where('source_document_type', 'PAYMENT')
            ->where('source_document_id', $payment->id)
            ->with('lines')
            ->first();
        $this->assertNotNull($entry);
        $this->assertEquals(
            round((float) $entry->lines->sum('debit'), 2),
            round((float) $entry->lines->sum('credit'), 2)
        );
        $this->assertEquals(round($cashBefore + 2500.00, 2), round((float) $this->cashAccount->fresh()->balance, 2));

        // Statement shows both invoice and payment with closing balance 0
        $statement = app(ReportService::class)->getCustomerStatement($customer->id, ['preset' => 'ALL_TIME']);
        $this->assertEquals(0.00, $statement['current_balance']);
        $this->assertEquals(0.00, $statement['closing_balance']);
        $this->assertCount(1, collect($statement['entries'])->where('type', 'PAYMENT'));
    }

    public function test_customer_statement_defaults_to_all_time(): void
    {
        $customer = Contact::create([
            'name'     => 'Default AllTime Cust ' . uniqid(),
            'type'     => 'CUSTOMER',
            'currency' => 'BDT',
        ]);

        $response = $this->actingAs($this->user)->get("/reports/customer-statement?contact_id={$customer->id}");
        $response->assertOk();
        $props = $response->original->getData()['page']['props'];
        $this->assertEquals('ALL_TIME', $props['filters']['preset']);
    }

    public function test_invoice_update_cannot_falsely_mark_paid_and_syncs_journal_acid(): void
    {
        $customer = Contact::create([
            'name'     => 'Acid Update Cust ' . uniqid(),
            'type'     => 'CUSTOMER',
            'currency' => 'BDT',
        ]);

        $this->actingAs($this->user)->post('/invoices', [
            'contact_id' => $customer->id,
            'issue_date' => '2026-11-01',
            'status'     => 'UNPAID',
            'line_items' => [
                ['description' => 'Item X', 'quantity' => 1, 'unit_price' => 1000],
            ],
        ])->assertSessionHasNoErrors();

        $invoice = Invoice::where('contact_id', $customer->id)->latest('id')->first();

        $this->actingAs($this->user)->post("/invoices/{$invoice->id}", [
            'issue_date' => '2026-11-01',
            'status'     => 'PAID', // attempt to falsely mark PAID with no payments
            'line_items' => [
                ['description' => 'Item X Updated', 'quantity' => 2, 'unit_price' => 1000],
            ],
        ])->assertSessionHasNoErrors();

        $invoice->refresh();
        $this->assertEquals('UNPAID', $invoice->status);
        $this->assertEquals(0.00, (float) $invoice->paid_amount);
        $this->assertEquals(2000.00, (float) $invoice->total_amount);

        // Journal entry must match updated 2000.00
        $entry = JournalEntry::where('source_document_type', 'INVOICE')
            ->where('source_document_id', $invoice->id)
            ->with('lines')
            ->first();
        $this->assertNotNull($entry);
        $this->assertEquals(2000.00, round((float) $entry->lines->sum('debit'), 2));
        $this->assertEquals(2000.00, round((float) $entry->lines->sum('credit'), 2));
    }

    public function test_unpaid_filter_excludes_partially_paid_invoices_and_bills(): void
    {
        $customer = Contact::create([
            'name'     => 'Filter Split Cust ' . uniqid(),
            'type'     => 'CUSTOMER',
            'currency' => 'BDT',
        ]);

        $unpaidNum = 'INV-FLT-UNP-' . uniqid();
        $partialNum = 'INV-FLT-PRT-' . uniqid();

        $this->actingAs($this->user)->post('/invoices', [
            'invoice_number' => $unpaidNum,
            'contact_id'     => $customer->id,
            'issue_date'     => '2026-11-01',
            'status'         => 'UNPAID',
            'line_items'     => [['description' => 'Unpaid Item', 'quantity' => 1, 'unit_price' => 1000]],
        ])->assertSessionHasNoErrors();

        $this->actingAs($this->user)->post('/invoices', [
            'invoice_number'     => $partialNum,
            'contact_id'         => $customer->id,
            'issue_date'         => '2026-11-02',
            'status'             => 'UNPAID',
            'deposit_amount'     => 400,
            'deposit_account_id' => $this->cashAccount->id,
            'line_items'         => [['description' => 'Partial Item', 'quantity' => 1, 'unit_price' => 1000]],
        ])->assertSessionHasNoErrors();

        $unpaidResp = $this->actingAs($this->user)->get('/invoices?status=UNPAID&search=' . urlencode('INV-FLT-'));
        $unpaidResp->assertOk();
        $unpaidNums = collect($unpaidResp->original->getData()['page']['props']['invoices']['data'])->pluck('invoice_number');
        $this->assertTrue($unpaidNums->contains($unpaidNum));
        $this->assertFalse($unpaidNums->contains($partialNum));

        $partialResp = $this->actingAs($this->user)->get('/invoices?status=PARTIALLY_PAID&search=' . urlencode('INV-FLT-'));
        $partialResp->assertOk();
        $partialNums = collect($partialResp->original->getData()['page']['props']['invoices']['data'])->pluck('invoice_number');
        $this->assertTrue($partialNums->contains($partialNum));
        $this->assertFalse($partialNums->contains($unpaidNum));
    }

    public function test_mark_bill_as_paid_creates_vendor_payment_and_clears_vendor_statement_balance(): void
    {
        $vendor = Contact::create([
            'name'     => 'MarkPaid Vendor ' . uniqid(),
            'type'     => 'VENDOR',
            'currency' => 'BDT',
        ]);

        $bill = Bill::create([
            'bill_number'  => 'BIL-MP-' . uniqid(),
            'contact_id'   => $vendor->id,
            'issue_date'   => '2026-11-01',
            'due_date'     => '2026-11-10',
            'status'       => 'UNPAID',
            'subtotal'     => 1800,
            'total_amount' => 1800,
            'paid_amount'  => 0,
        ]);

        $this->actingAs($this->user)->post("/bills/{$bill->id}/mark-paid", [
            'account_id'     => $this->cashAccount->id,
            'payment_method' => 'CASH',
        ])->assertSessionHasNoErrors();

        $bill->refresh();
        $vendor->refresh();
        $this->assertEquals('PAID', $bill->status);
        $this->assertEquals(1800.00, (float) $bill->paid_amount);
        $this->assertEquals(0.00, (float) $vendor->current_balance);

        $payment = Payment::where('bill_id', $bill->id)->where('type', 'VENDOR_PAYMENT')->first();
        $this->assertNotNull($payment);
        $this->assertEquals(1800.00, (float) $payment->amount);

        $stmt = app(ReportService::class)->getVendorStatement($vendor->id, ['preset' => 'ALL_TIME']);
        $this->assertEquals(0.00, $stmt['current_balance']);
        $this->assertEquals(0.00, $stmt['closing_balance']);
    }

    public function test_invoice_creation_survives_orphan_journal_entry_number_collision(): void
    {
        $customer = Contact::create([
            'name'     => 'Orphan JRN Cust ' . uniqid(),
            'type'     => 'CUSTOMER',
            'currency' => 'BDT',
        ]);

        $invNum = 'INV-ORPH-' . uniqid();

        JournalEntry::create([
            'entry_number' => 'JRN-INV-' . $invNum,
            'date'         => '2026-11-01',
            'status'       => 'POSTED',
            'description'  => 'Stale orphan entry',
        ]);

        $this->actingAs($this->user)->post('/invoices', [
            'invoice_number' => $invNum,
            'contact_id'     => $customer->id,
            'issue_date'     => '2026-11-01',
            'status'         => 'UNPAID',
            'line_items'     => [['description' => 'Orphan Test', 'quantity' => 1, 'unit_price' => 500]],
        ])->assertSessionHasNoErrors();

        $this->assertDatabaseHas('invoices', ['invoice_number' => $invNum]);
    }
}
