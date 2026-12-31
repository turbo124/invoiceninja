<?php

namespace Tests\Feature\PaymentLink;

use App\Factory\PaymentFactory;
use App\Http\Controllers\ClientPortal\PaymentController;
use App\Models\Client;
use App\Models\CompanyGateway;
use App\Models\Credit;
use App\Models\GatewayType;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentHash;
use App\Models\Product;
use App\Models\RecurringInvoice;
use App\Models\Subscription;
use App\Services\ClientPortal\InstantPayment;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\MockUnitData;
use Tests\TestCase;

class CreditResponseTest extends TestCase
{
    use DatabaseTransactions;
    use MockUnitData;

    protected function setUp(): void
    {
        parent::setUp();
        $this->makeTestData();
        $this->client->settings = (object) ['use_credits_payment' => 'option'];
        $this->client->save();
        $this->actingAs($this->primary_contact, 'contact');
    }

    private function checkout(int $credit, string $kind): array
    {
        $owner = ['company_id' => $this->company->id, 'user_id' => $this->user->id];
        $product = Product::factory()->create($owner + [
            'price' => 100, 'tax_rate1' => 0, 'tax_rate2' => 0, 'tax_rate3' => 0,
        ]);
        $field = $kind === 'single' ? 'product_ids' : 'recurring_product_ids';
        $link = Subscription::factory()->create($owner + [
            $field => $product->hashed_id, 'webhook_configuration' => [],
        ]);
        $order = $link->service()->createInvoice(['client_id' => $this->client->id])
            ->service()->markSent()->save();

        $note = Credit::factory()->create($owner + [
            'client_id' => $this->client->id, 'due_date' => null, 'amount' => $credit,
            'balance' => $credit, 'status_id' => Credit::STATUS_SENT,
        ]);
        $orders = [$order];
        $data = [
            'company_gateway_id' => CompanyGateway::GATEWAY_CREDIT,
            'payment_method_id' => GatewayType::CREDIT,
        ];
        if ($kind === 'bulk') {
            $order->forceFill(['subscription_id' => null, 'is_proforma' => false])->saveQuietly();
            $other = $order->replicate();
            $other->number = 'BULK-2';
            $other->saveQuietly();
            $orders[] = $other;
        } else {
            $data['hash'] = Str::random(32);
            Cache::put($data['hash'], [
                'context' => 'purchase', 'invoice_id' => $order->hashed_id,
                'client_id' => $this->client->hashed_id, 'subscription_id' => $link->hashed_id,
            ], 60);
        }
        $data['payable_invoices'] = array_map(fn ($i) => [
            'invoice_id' => $i->hashed_id, 'amount' => $i->balance,
        ], $orders);
        $view = (new InstantPayment(new Request($data)))->run();
        $hash = PaymentHash::where('hash', $view->getData()['payment_hash'])->sole();
        return [$orders, $hash, $note];
    }

    public static function cases(): array
    {
        return [
            'recurring purchase' => ['recurring', 100, 0, 1],
            'single purchase' => ['single', 100, 0, 0],
            'partial credit' => ['recurring', 30, 70, 0],
            'two ordinary invoices' => ['bulk', 200, 0, 0],
        ];
    }

    #[DataProvider('cases')]
    public function testCreditCheckout(string $kind, int $credit, int $due, int $plans): void
    {
        [$orders, $hash, $note] = $this->checkout($credit, $kind);
        $response = app(PaymentController::class)->credit_response(new Request(['payment_hash' => $hash->hash]));
        $this->assertTrue($response->isRedirect());
        $hash->refresh();
        $this->assertEquals(Payment::STATUS_COMPLETED, $hash->payment->status_id);
        $this->assertEquals(0, $note->fresh()->balance);
        foreach ($orders as $order) {
            $order->refresh();
            $this->assertEquals($due, $order->balance);
            $this->assertEquals($due ? Invoice::STATUS_PARTIAL : Invoice::STATUS_PAID, $order->status_id);
            $this->assertSame($hash->payment_id, $order->payments()->sole()->id);
        }
        $this->assertSame($plans, RecurringInvoice::where('client_id', $this->client->id)->count());
    }

    public static function invalidatedCheckouts(): array
    {
        return [
            'credit disabled' => ['disabled', 403],
            'credit expired' => ['expired', 403],
            'credit exhausted' => ['spent', 403],
            'no credit quoted' => ['no quote', 403],
            'payment already assigned' => ['assigned', 409],
            'invoice already paid' => ['paid', 409],
            'deleted recurring order' => ['deleted', 404],
            'archived one-time order' => ['archived', 404, 'single'],
            'one of two invoices unavailable' => ['archived', 404, 'bulk'],
            'invoice reassigned' => ['reassigned', 404],
            'empty order list' => ['empty', 422],
            'checkout missing its invoice reference' => ['unbound', 422],
            'invoice detached from subscription' => ['detached', 422],
        ];
    }

    #[DataProvider('invalidatedCheckouts')]
    public function testInvalidCheckoutStopsBeforeAnyWrite(string $state, int $status, string $kind = 'recurring'): void
    {
        [$orders, $hash, $note] = $this->checkout(100, $kind);
        $order = $orders[0];

        if ($state === 'assigned') {
            $payment = PaymentFactory::create($order->company_id, $order->user_id, $order->client_id);
            $payment->saveQuietly();
            $hash->payment()->associate($payment)->save();
        } else {
            match ($state) {
                'disabled' => $this->client->forceFill(['settings' => (object) ['use_credits_payment' => 'off']])->save(),
                'expired' => $note->forceFill(['due_date' => today()->subDay()->toDateString()])->saveQuietly(),
                'spent' => $note->forceFill(['balance' => 0])->saveQuietly(),
                'no quote' => $hash->withData('credits', 0),
                'paid' => $order->forceFill(['status_id' => Invoice::STATUS_PAID, 'balance' => 0])->saveQuietly(),
                'deleted' => $order->forceFill(['is_deleted' => true])->saveQuietly(),
                'archived' => last($orders)->deleteQuietly(),
                'reassigned' => $order->client()->associate(Client::factory()->create([
                    'company_id' => $this->company->id, 'user_id' => $this->user->id,
                ]))->saveQuietly(),
                'empty' => $hash->withData('invoices', []),
                'unbound' => $hash->withData('billing_context', collect($hash->data->billing_context)->except('invoice_id')->all()),
                'detached' => $order->forceFill(['subscription_id' => null])->saveQuietly(),
            };
        }

        // A transaction rollback alone would hide a late rejection.
        DB::connection()->beforeExecuting(static function (string $sql): void {
            if (preg_match('/^\s*(insert|update|delete|replace)\b/i', $sql)) {
                self::fail('Invalid credit checkout attempted a database write.');
            }
        });

        try {
            app(PaymentController::class)->credit_response(new Request(['payment_hash' => $hash->hash]));
            $this->fail('Expected checkout to be rejected.');
        } catch (HttpException $e) {
            $this->assertSame($status, $e->getStatusCode());
        }
    }
}
