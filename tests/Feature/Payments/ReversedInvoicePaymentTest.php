<?php

namespace Tests\Feature\Payments;

use App\DataMapper\ClientSync;
use App\DataMapper\InvoiceSync;
use App\DataMapper\QuickbooksSettings;
use App\Import\Providers\QBBackup;
use App\Models\Client;
use App\Models\CompanyLedger;
use App\Models\Credit;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Paymentable;
use App\Services\Invoice\AutoBillInvoice;
use App\Services\Quickbooks\Invoice\AttachInvoicePayments;
use App\Services\Quickbooks\QuickbooksService;
use App\Services\Quickbooks\Transformers\PaymentTransformer;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Session;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\MockAccountData;
use Tests\TestCase;

class ReversedInvoicePaymentTest extends TestCase
{
    use DatabaseTransactions;
    use MockAccountData;

    private string $clientId;
    private string $invoiceId;

    protected function setUp(): void
    {
        parent::setUp();
        Session::start();
        $this->makeTestData();
        $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
        ]);
        $this->clientId = $this->postJson('/api/v1/clients', [
            'name' => 'Reversal checks',
            'contacts' => [['email' => 'reversal@example.test']],
        ])->assertOk()->json('data.id');
        $this->invoiceId = $this->document('invoices?mark_sent=true', 200);
    }

    #[TestWith([100], 'reversed with a residual invoice balance')]
    #[TestWith([200], 'reversed with zero balance')]
    public function testReversedInvoiceCannotBeEditedOrMarkedPaid(int $paid): void
    {
        $this->existingReversedInvoice($paid);
        $before = $this->state();
        $path = "/api/v1/invoices/{$this->invoiceId}";
        $this->patchJson($path, ['private_notes' => 'Changed'])->assertUnprocessable()->assertJsonValidationErrors('status_id');
        $this->putJson($path . '?paid=true', ['status_id' => Invoice::STATUS_SENT])
            ->assertUnprocessable()->assertJsonValidationErrors('status_id');
        // A rejected request must not take the mark-paid cache lock.
        $this->patchJson($path, ['paid' => true])->assertUnprocessable()->assertJsonValidationErrors('status_id');
        $this->assertEquals($before, $this->state());
    }

    public function testOrdinaryCreditAcceptsEmptyLinkOnFullUpdateButCannotBecomeAReversal(): void
    {
        $this->cash(200, $this->invoiceId);
        $id = $this->document('credits', 50);
        $path = "/api/v1/credits/{$id}";
        $payload = $this->getJson($path)->assertOk()->json('data');
        $payload['private_notes'] = 'Ordinary credit';
        $this->putJson($path, $payload)->assertOk()->assertJsonPath('data.private_notes', 'Ordinary credit');
        $this->assertNull(Credit::findOrFail($this->decodePrimaryKey($id))->invoice_id);

        $before = $this->state();
        $payload['invoice_id'] = $this->invoiceId;
        $payload['line_items'][0]['cost'] = 100;
        $this->putJson($path, $payload)->assertUnprocessable()->assertJsonValidationErrors('invoice_id');
        $this->assertEquals($before, $this->state());
    }

    #[TestWith([0], 'unpaid')]
    #[TestWith([100], 'partially paid')]
    #[TestWith([200], 'paid')]
    public function testCreditCreationCannotReverseAnInvoice(int $paid): void
    {
        if ($paid > 0) {
            $this->cash($paid, $this->invoiceId);
        }

        $before = $this->state();
        $this->postJson('/api/v1/credits?mark_sent=true', [
            'client_id' => $this->clientId,
            'invoice_id' => $this->invoiceId,
            'line_items' => [['quantity' => 1, 'cost' => 200]],
        ])->assertUnprocessable()->assertJsonValidationErrors('invoice_id');

        $this->assertEquals($before, $this->state());
    }

    public function testCreditPatchRejectsAnInvoiceLinkWithALocalizedMessage(): void
    {
        $id = $this->document('credits', 50);
        $before = $this->state();
        $response = $this->patchJson("/api/v1/credits/{$id}", [
            'client_id' => $this->clientId, 'invoice_id' => $this->invoiceId,
        ])->assertUnprocessable()->assertJsonValidationErrors('invoice_id');
        $this->assertNotSame('texts.locked_credit', $response->json('errors.invoice_id.0'));
        $this->assertSame(ctrans('texts.locked_credit'), $response->json('errors.invoice_id.0'));
        $this->assertEquals($before, $this->state());
    }

    #[TestWith(['mark_paid'])]
    #[TestWith(['auto_bill'])]
    public function testReversedInvoiceRejectsSingleAndBulkPaymentActions(string $action): void
    {
        $this->existingReversedInvoice(200);
        $otherId = $this->document('invoices?mark_sent=true', 50);
        $before = $this->state();
        $this->getJson("/api/v1/invoices/{$this->invoiceId}/{$action}")
            ->assertUnprocessable()->assertJsonValidationErrors('action');
        $this->postJson("/api/v1/invoices/bulk?action={$action}", ['ids' => [$otherId, $this->invoiceId]])
            ->assertUnprocessable()->assertJsonValidationErrors('action');
        $this->assertEquals($before, $this->state());
    }

    #[TestWith(['POST', 'cash'])]
    #[TestWith(['PUT', 'cash'])]
    #[TestWith(['PATCH', 'credit'])]
    #[TestWith(['PUT', 'mixed'])]
    #[TestWith(['PATCH', 'partially refunded'])]
    public function testReversedInvoiceRejectsTheEntireAllocation(string $method, string $funding): void
    {
        $this->existingReversedInvoice(100);
        $otherId = $this->document('invoices?mark_sent=true', 50);
        $payload = ['invoices' => [
            ['invoice_id' => $otherId, 'amount' => 10],
            ['invoice_id' => $this->invoiceId, 'amount' => 10],
        ]];
        if (in_array($funding, ['credit', 'mixed'], true)) {
            $payload['credits'] = [['credit_id' => $this->document('credits', 25), 'amount' => $funding === 'credit' ? 20 : 10]];
        }
        $path = '/api/v1/payments';
        if ($method === 'POST') {
            $payload += ['client_id' => $this->clientId, 'amount' => 20];
        } else {
            $id = $this->cash(30);
            $path .= "/{$id}";
            if ($funding === 'partially refunded') {
                $this->postJson('/api/v1/payments/refund?email_receipt=false', [
                    'id' => $id, 'date' => now()->toDateString(), 'amount' => 10,
                ])->assertOk();
            }
        }

        $before = $this->state();
        $this->json($method, $path, $payload)->assertUnprocessable()->assertJsonValidationErrors('invoices');
        $this->assertEquals($before, $this->state());
    }

    #[TestWith(['deleted'])]
    #[TestWith(['paid'])]
    #[TestWith(['cancelled'])]
    public function testExistingPaymentCannotBeAppliedToAnInactiveInvoice(string $state): void
    {
        if ($state === 'paid') {
            $this->cash(200, $this->invoiceId);
        } else {
            $action = $state === 'deleted' ? 'delete' : 'cancel';
            $this->postJson("/api/v1/invoices/bulk?action={$action}", ['ids' => [$this->invoiceId]])->assertOk();
        }
        $id = $this->cash(20);
        $before = $this->state();
        $this->putJson("/api/v1/payments/{$id}", [
            'invoices' => [['invoice_id' => $this->invoiceId, 'amount' => 10]],
        ])->assertUnprocessable()->assertJsonValidationErrors('invoices');
        $this->assertEquals($before, $this->state());
    }

    public function testExistingPaymentStillAppliesToDraftSentAndPartialInvoices(): void
    {
        $draftId = $this->document('invoices', 50);
        $id = $this->cash(40);
        foreach (['PUT', 'PATCH'] as $method) {
            $this->json($method, "/api/v1/payments/{$id}", ['invoices' => [
                ['invoice_id' => $draftId, 'amount' => 10],
                ['invoice_id' => $this->invoiceId, 'amount' => 10],
            ]])->assertOk();
        }

        $payment = Payment::findOrFail($this->decodePrimaryKey($id));
        $this->assertEquals(40, $payment->applied);
        $this->assertEquals(40, $payment->client->paid_to_date);
        $this->assertEquals(210, $payment->client->balance);
        $this->assertEquals(2, $payment->client->invoices()->where('status_id', Invoice::STATUS_PARTIAL)->count());
        $this->putJson("/api/v1/invoices/{$draftId}?paid=true", [])->assertOk();
        $this->assertEquals(180, $payment->client->fresh()->balance);
        $this->assertEquals(70, $payment->client->fresh()->paid_to_date);
    }

    #[TestWith(['markPaid'])]
    #[TestWith(['applyPaymentAmount'])]
    #[TestWith(['autoBill'])]
    public function testReversedInvoiceCannotBeSettledByTheInvoiceService(string $operation): void
    {
        $invoice = $this->existingReversedInvoice($operation === 'autoBill' ? 200 : 100);
        $before = $this->state();
        match ($operation) {
            'markPaid' => $invoice->service()->markPaid()->save(),
            'applyPaymentAmount' => $invoice->service()->applyPaymentAmount(10)->save(),
            'autoBill' => (new AutoBillInvoice($invoice, $invoice->company->db))->run(),
        };
        $this->assertEquals($before, $this->state());
    }

    // #[TestWith(['cash'])]
    // #[TestWith(['credit'])]
    // #[TestWith(['autobill cash'])]
    // #[TestWith(['autobill credit'])]
    // #[TestWith(['QuickBooks'])]
    // public function testReversalRejectsInternalPaymentApplications(string $operation): void
    // {
    //     $invoice = $this->existingReversedInvoice(100);
    //     $payment = Payment::findOrFail($this->decodePrimaryKey($this->cash(20)));
    //     if ($operation === 'QuickBooks') {
    //         $invoice->sync = InvoiceSync::fromArray(['qb_id' => '123']);
    //         $invoice->saveQuietly();
    //     }
    //     $before = $this->state();
    //     match ($operation) {
    //         'cash' => $invoice->service()->applyPayment($payment, 10)->save(),
    //         'credit' => $payment->service()->applyCreditsToInvoice($invoice),
    //         'autobill cash' => (new AutoBillInvoice($invoice, $invoice->company->db))->applyUnappliedPayment(),
    //         'autobill credit' => (new AutoBillInvoice($invoice, $invoice->company->db))->applyCreditPayment(),
    //         'QuickBooks' => (new PaymentTransformer($invoice->company))->associatePaymentToInvoice($payment, [
    //             'invoice_id' => '123',
    //             'Line' => [['LinkedTxn' => ['TxnType' => 'Invoice', 'TxnId' => '123'], 'Amount' => 10]],
    //         ]),
    //     };
    //     $this->assertEquals($before, $this->state());
    // }

    public function testPaymentUpdateRejectsTheReversedInvoiceAndLeavesAllFundsAvailable(): void
    {
        $this->existingReversedInvoice(100);
        $otherId = $this->document('invoices?mark_sent=true', 50);
        $paymentId = $this->cash(20);
        $path = "/api/v1/payments/{$paymentId}";
        $before = $this->state();

        $this->putJson($path, [
            'client_id' => $this->clientId,
            'invoices' => [
                ['invoice_id' => $otherId, 'amount' => 10],
                ['invoice_id' => $this->invoiceId, 'amount' => 10],
            ],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['invoices', 'invoices.1.invoice_id'])
            ->assertJsonMissingValidationErrors('invoices.0.invoice_id');

        $this->assertEquals($before, $this->state());

        $this->putJson($path, [
            'client_id' => $this->clientId,
            'invoices' => [['invoice_id' => $otherId, 'amount' => 20]],
        ])->assertOk();
        $this->assertEquals(20, Payment::findOrFail($this->decodePrimaryKey($paymentId))->applied);
        $this->assertEquals(30, Invoice::findOrFail($this->decodePrimaryKey($otherId))->balance);
    }

    public function testMarkPaidRechecksStatusOnAnInvoiceLoadedBeforeReversal(): void
    {
        $stale = Invoice::findOrFail($this->decodePrimaryKey($this->invoiceId));
        $this->existingReversedInvoice(100);
        $before = $this->state();
        $stale->service()->markPaid()->save();
        $this->assertEquals($before, $this->state());
    }

    // public function testQuickbooksAttachmentSkipsReversedInvoiceBeforeFetchingPayments(): void
    // {
    //     $invoice = $this->existingReversedInvoice(100);
    //     $before = $this->state();
    //     $service = \Mockery::mock(QuickbooksService::class);
    //     $service->company = $invoice->company;
    //     $service->shouldNotReceive('sdk');
    //     (new AttachInvoicePayments($service))->attach($invoice, ['456']);
    //     $this->assertEquals($before, $this->state());
    // }

    // #[TestWith(['backup', true])]
    // #[TestWith(['backup', false])]
    // #[TestWith(['payment', true])]
    // #[TestWith(['payment', false])]
    // public function testQuickbooksImportOnlyPostsAgainstOpenInvoices(string $source, bool $reversed): void
    // {
    //     config(['services.quickbooks.client_id' => null]);
    //     $invoice = $reversed ? $this->existingReversedInvoice(100) : Invoice::findOrFail($this->decodePrimaryKey($this->invoiceId));
    //     $invoice->sync = InvoiceSync::fromArray(['qb_id' => '123']);
    //     $invoice->saveQuietly();
    //     $invoice->client->sync = ClientSync::fromArray(['qb_id' => '789']);
    //     $invoice->client->saveQuietly();
    //     $company = $invoice->company;
    //     $company->quickbooks = new QuickbooksSettings();
    //     $payments = [[
    //         'Id' => '456', 'CustomerRef' => '789', 'CurrencyRef' => 'USD', 'invoice_id' => '123', 'TotalAmt' => 10,
    //         'Line' => [['LinkedTxn' => ['TxnType' => 'Invoice', 'TxnId' => '123'], 'Amount' => 10]],
    //     ]];
    //     $before = $this->state();
    //     if ($source === 'backup') {
    //         $file = tempnam(sys_get_temp_dir(), 'qb_test_');
    //         $hash = basename($file);
    //         try {
    //             $zip = new \ZipArchive();
    //             $zip->open($file, \ZipArchive::OVERWRITE);
    //             $zip->addFromString('backup.json', json_encode(['payments' => $payments], JSON_THROW_ON_ERROR));
    //             $zip->close();
    //             Cache::put($hash . '-backup', base64_encode(file_get_contents($file)));
    //             (new QBBackup(['hash' => $hash, 'import_type' => 'payment'], $company))->payment();
    //         } finally {
    //             Cache::forget($hash . '-backup');
    //             unlink($file);
    //         }
    //     } else {
    //         (new QuickbooksService($company))->payment->importToNinja($payments);
    //     }

    //     if ($reversed) {
    //         $this->assertEquals($before, $this->state());
    //     } else {
    //         $this->assertEquals(190, $invoice->fresh()->balance);
    //         $this->assertEquals(10, $invoice->fresh()->paid_to_date);
    //         $this->assertEquals(10, $invoice->payments()->firstOrFail()->pivot->amount);
    //     }
    // }

    private function document(string $endpoint, int $amount): string
    {
        return $this->postJson("/api/v1/{$endpoint}", [
            'client_id' => $this->clientId,
            'line_items' => [['product_key' => 'Service', 'cost' => $amount, 'quantity' => 1]],
        ])->assertOk()->json('data.id');
    }

    private function cash(int $amount, ?string $invoiceId = null): string
    {
        return $this->postJson('/api/v1/payments', [
            'client_id' => $this->clientId,
            'amount' => $amount,
            'email_receipt' => 'false',
            'invoices' => $invoiceId ? [['invoice_id' => $invoiceId, 'amount' => $amount]] : [],
        ])->assertOk()->json('data.id');
    }

    private function existingReversedInvoice(int $paid): Invoice
    {
        $this->cash($paid, $this->invoiceId);
        $invoice = Invoice::findOrFail($this->decodePrimaryKey($this->invoiceId));
        // Existing reversed invoices still need settlement guards after removal of the action.
        $invoice->status_id = Invoice::STATUS_REVERSED;
        $invoice->saveQuietly();

        return $invoice;
    }

    private function state(): array
    {
        $client = Client::findOrFail($this->decodePrimaryKey($this->clientId));
        $payments = $client->payments()->orderBy('id')->get();

        return [
            'client' => $client->only(['balance', 'paid_to_date', 'payment_balance', 'credit_balance']),
            'invoices' => $client->invoices()->orderBy('id')->get()->map->getAttributes()->all(),
            'credits' => $client->credits()->orderBy('id')->get()->map->getAttributes()->all(),
            'payments' => $payments->map->getAttributes()->all(),
            'applications' => Paymentable::withTrashed()->whereIn('payment_id', $payments->modelKeys())->orderBy('id')->get()->map->getAttributes()->all(),
            'ledger' => CompanyLedger::where('client_id', $client->id)->orderBy('id')->get()->map->getAttributes()->all(),
        ];
    }
}
