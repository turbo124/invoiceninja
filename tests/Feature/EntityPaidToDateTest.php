<?php

/**
 * Invoice Ninja (https://invoiceninja.com).
 *
 * @link https://github.com/invoiceninja/invoiceninja source repository
 *
 * @copyright Copyright (c) 2021. Invoice Ninja LLC (https://invoiceninja.com)
 *
 * @license https://www.elastic.co/licensing/elastic-license
 */

namespace Tests\Feature;

use App\Factory\InvoiceItemFactory;
use App\Jobs\Ninja\CheckCompanyData;
use App\Models\Client;
use App\Models\Invoice;
use App\Models\Payment;
use App\Utils\Traits\MakesHash;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Session;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\MockAccountData;
use Tests\TestCase;

/**
 *
 */
class EntityPaidToDateTest extends TestCase
{
    use MakesHash;
    use DatabaseTransactions;
    use MockAccountData;

    protected function setUp(): void
    {
        parent::setUp();

        Session::start();
        Model::reguard();

        $this->makeTestData();
        $this->withoutExceptionHandling();

        $this->withoutMiddleware(
            ThrottleRequests::class
        );
    }

    public function testPaidToDateWithMarkPaidAction()
    {
        $invoice = $this->bootNewInvoice();

        $this->assertEquals($invoice->balance, 0);
        $this->assertEquals($invoice->paid_to_date, 0);

        $invoice->service()->markSent()->save();

        $this->assertEquals($invoice->balance, 20);

        $invoice = $invoice->service()->markPaid()->save();

        $this->assertEquals($invoice->paid_to_date, 20);
    }

    public function testRejectedReversalPreservesInvoiceAndClientPaidToDate(): void
    {
        $invoice = $this->bootNewInvoice();

        $invoice = $invoice->service()->markPaid()->save();

        $this->assertEquals(20, $invoice->paid_to_date);

        $this->withExceptionHandling()->postJson('/api/v1/credits', [
            'client_id' => $invoice->client->hashed_id,
            'invoice_id' => $invoice->hashed_id,
            'line_items' => [['quantity' => 1, 'cost' => 20]],
        ])->assertUnprocessable()->assertJsonValidationErrors('invoice_id');

        $this->assertEquals(20, $invoice->fresh()->paid_to_date);
        $this->assertEquals(20, $invoice->client->fresh()->paid_to_date);
        $this->assertEquals(0, $invoice->client->credits()->count());
    }

    public function testCompanyCheckReconcilesMixedPaymentAndDetectsAnIncorrectInvoiceBalance(): void
    {
        $invoice = $this->bootNewInvoice()->service()->markSent()->save();
        $client = $invoice->client;
        $creditId = $this->postJson('/api/v1/credits', [
            'client_id' => $client->hashed_id,
            'line_items' => [['quantity' => 1, 'cost' => 5]],
        ])->assertOk()->json('data.id');
        $this->postJson('/api/v1/payments', [
            'client_id' => $client->hashed_id,
            'amount' => 10,
            'credits' => [['credit_id' => $creditId, 'amount' => 5]],
            'invoices' => [['invoice_id' => $invoice->hashed_id, 'amount' => 15]],
        ])->assertOk();

        $invoice->refresh();
        $this->assertEquals(5, $invoice->balance);
        $this->assertEquals(15, $invoice->payments()->sole()->pivot->amount);

        $company = $invoice->company;
        $client->refresh()->setRelation('invoices', collect([$invoice]));
        $company->setRelation('clients', collect([$client]));
        $result = (new CheckCompanyData($company, 'mixed-payment'))->handle();
        $this->assertContains('0 clients with incorrect invoice balances', $result);

        $invoice->balance = 10;
        $result = (new CheckCompanyData($company, 'mixed-payment'))->handle();
        $this->assertContains('1 clients with incorrect invoice balances', $result);
        $this->assertSame('errors', $result['status']);
    }

    public function testCompanyCheckCountsCashOnceAsItIsAppliedRefundedAndDeleted(): void
    {
        $invoice = $this->bootNewInvoice()->service()->markSent()->save();
        $client = $invoice->client;
        $paymentId = $this->postJson('/api/v1/payments', [
            'client_id' => $client->hashed_id,
            'amount' => 150,
        ])->assertOk()->json('data.id');
        $this->assertPaidToDateReconciles($client, 150);

        $this->putJson("/api/v1/payments/{$paymentId}", [
            'invoices' => [['invoice_id' => $invoice->hashed_id, 'amount' => 10]],
        ])->assertOk();
        $this->assertPaidToDateReconciles($client, 150);

        $this->postJson('/api/v1/payments/refund?email_receipt=false', [
            'id' => $paymentId,
            'date' => now()->toDateString(),
            'invoices' => [['invoice_id' => $invoice->hashed_id, 'amount' => 5]],
        ])->assertOk();
        $this->assertPaidToDateReconciles($client, 145);

        $this->deleteJson("/api/v1/payments/{$paymentId}")->assertOk();
        $this->assertPaidToDateReconciles($client, 0);
    }

    #[TestWith([0], 'credit only')]
    #[TestWith([10], 'mixed payment')]
    public function testCompanyCheckCountsMultipleCreditsNetOfRefunds(int $cash): void
    {
        $invoice = $this->bootNewInvoice()->service()->markSent()->save();
        $client = $invoice->client;
        $credits = [];
        foreach ([4, 6] as $amount) {
            $id = $this->postJson('/api/v1/credits', [
                'client_id' => $client->hashed_id,
                'line_items' => [['quantity' => 1, 'cost' => $amount]],
            ])->assertOk()->json('data.id');
            $credits[] = ['credit_id' => $id, 'amount' => $amount];
        }

        $paymentId = $this->postJson('/api/v1/payments', [
            'client_id' => $client->hashed_id,
            'amount' => $cash,
            'credits' => $credits,
            'invoices' => [['invoice_id' => $invoice->hashed_id, 'amount' => $cash + 10]],
        ])->assertOk()->json('data.id');
        $this->assertPaidToDateReconciles($client, $cash + 10);

        $this->postJson('/api/v1/payments/refund?email_receipt=false', [
            'id' => $paymentId,
            'date' => now()->toDateString(),
            'invoices' => [['invoice_id' => $invoice->hashed_id, 'amount' => 7]],
        ])->assertOk();
        $this->assertPaidToDateReconciles($client, $cash + 3);
    }

    public function testCompanyCheckIncludesArchivedPaymentsAndCountsNegativeCreditSettlementOnce(): void
    {
        $client = $this->bootNewInvoice()->client;
        $paymentId = $this->postJson('/api/v1/payments', [
            'client_id' => $client->hashed_id,
            'amount' => 50,
        ])->assertOk()->json('data.id');
        Payment::findOrFail($this->decodePrimaryKey($paymentId))->delete();

        $creditId = $this->postJson('/api/v1/credits?mark_sent=true', [
            'client_id' => $client->hashed_id,
            'line_items' => [['quantity' => 1, 'cost' => -10]],
        ])->assertOk()->json('data.id');
        $this->postJson('/api/v1/credits/bulk?action=mark_paid', ['ids' => [$creditId]])->assertOk();
        $this->assertPaidToDateReconciles($client, 40);
    }

    public function testCompanyCheckCountsMismatchedClientsWithoutCorrectingThem(): void
    {
        $clients = collect([$this->bootNewInvoice()->client, $this->bootNewInvoice()->client]);
        foreach ($clients as $client) {
            $client->paid_to_date = '0.000001';
            $client->saveQuietly();
        }

        $company = $this->company->setRelation('clients', $clients);
        $result = (new CheckCompanyData($company, 'incorrect-ptd'))->handle();
        $this->assertContains('2 clients with incorrect paid to dates', $result);
        $this->assertSame('errors', $result['status']);
        foreach ($clients as $client) {
            $this->assertEquals('0.000001', $client->fresh()->paid_to_date);
        }
    }

    private function assertPaidToDateReconciles(Client $client, int $expected): void
    {
        $client = $client->fresh();
        $this->assertEquals($expected, $client->paid_to_date);
        $company = $client->company->setRelation('clients', collect([$client]));
        $result = (new CheckCompanyData($company, 'client-ptd'))->handle();
        $this->assertContains('0 clients with incorrect paid to dates', $result);
        $this->assertSame('success', $result['status'], json_encode($result));
    }

    private function bootNewInvoice()
    {
        $data = [
            'name' => 'A Nice Client',
        ];

        $response = $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
        ])->post('/api/v1/clients', $data);

        $response->assertStatus(200);

        $arr = $response->json();

        $client_hash_id = $arr['data']['id'];
        $client = Client::find($this->decodePrimaryKey($client_hash_id));

        $this->assertEquals($client->balance, 0);
        $this->assertEquals($client->paid_to_date, 0);
        //create new invoice.

        $line_items = [];

        $item = InvoiceItemFactory::create();
        $item->quantity = 1;
        $item->cost = 10;

        $line_items[] = (array) $item;

        $item = InvoiceItemFactory::create();
        $item->quantity = 1;
        $item->cost = 10;

        $line_items[] = (array) $item;

        $invoice = [
            'status_id' => 1,
            'number' => '',
            'discount' => 0,
            'is_amount_discount' => 1,
            'po_number' => '3434343',
            'public_notes' => 'notes',
            'is_deleted' => 0,
            'custom_value1' => 0,
            'custom_value2' => 0,
            'custom_value3' => 0,
            'custom_value4' => 0,
            'client_id' => $client_hash_id,
            'line_items' => (array) $line_items,
        ];

        $response = $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
        ])->post('/api/v1/invoices/', $invoice)
            ->assertStatus(200);

        $arr = $response->json();

        $invoice_one_hashed_id = $arr['data']['id'];

        return Invoice::find($this->decodePrimaryKey($invoice_one_hashed_id));
    }
}
