<?php

/**
 * Invoice Ninja (https://invoiceninja.com).
 *
 * @link https://github.com/invoiceninja/invoiceninja source repository
 *
 * @copyright Copyright (c) 2026. Invoice Ninja LLC (https://invoiceninja.com)
 *
 * @license https://www.elastic.co/licensing/elastic-license
 */

namespace Tests\Feature\Payments;

use App\Console\Commands\CheckData;
use App\Factory\CreditFactory;
use App\Factory\InvoiceFactory;
use App\Factory\InvoiceItemFactory;
use App\Helpers\Invoice\InvoiceSum;
use App\Models\Client;
use App\Models\Activity;
use App\Models\CompanyGateway;
use App\Models\Credit;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Paymentable;
use App\Repositories\CreditRepository;
use App\Events\Payment\PaymentWasRefunded;
use App\Listeners\Activity\PaymentRefundedActivity;
use App\PaymentDrivers\LawPay\Jobs\LawPayWebhook;
use App\Utils\Traits\MakesHash;
use Illuminate\Console\OutputStyle;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Str;
use Illuminate\Support\Testing\Fakes\QueueFake;
use ReflectionMethod;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Tests\MockUnitData;
use Tests\TestCase;

/**
 * Credit/payment lifecycle regressions reproduced during the balance investigation.
 * Assertions describe the required accounting, so known defects fail these tests.
 */
class CreditPaymentBalanceRegressionTest extends TestCase
{
    use DatabaseTransactions;
    use MakesHash;
    use MockUnitData;

    protected function setUp(): void
    {
        parent::setUp();

        config(['cache.default' => 'array', 'scout.driver' => null]);
        Session::start();
        Model::reguard();

        Queue::swap(new class($this->app) extends QueueFake {
            // TokenAuth registers this hook even when queued side effects are faked.
            public function createPayloadUsing($callback): void {}
        });
        Mail::fake();
        Http::preventStrayRequests();

        $this->makeTestData();
        $this->client->forceFill([
            'balance' => 0,
            'paid_to_date' => 0,
            'credit_balance' => 0,
        ])->saveQuietly();

        $this->withoutExceptionHandling();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->withHeaders([
            'X-API-TOKEN' => $this->token,
            'X-API-SECRET' => config('ninja.api_secret'),
        ]);
    }

    public function testDeletingNewMixedPaymentRestoresAllBalances(): void
    {
        $invoice = $this->createInvoice(150);
        $credit = $this->createCredit(50);
        $payment = $this->createPayment(100, [[$invoice, 150]], [[$credit, 50]]);

        $this->assertClientTotals(0, 150, 0);
        $this->deletePayment($payment);

        $this->assertClientTotals(150, 0, 50);
        $this->assertEquals(150, $invoice->fresh()->balance);
        $this->assertEquals(0, $invoice->fresh()->paid_to_date);
        $this->assertEquals(50, $credit->fresh()->balance);
        $this->assertEquals(0, $credit->fresh()->paid_to_date);
    }

    public function testDeletingCreditBeforePaymentPreservesItsRestorableBalance(): void
    {
        $invoice = $this->createInvoice(150);
        $credit = $this->createCredit(50);
        $payment = $this->createPayment(100, [[$invoice, 150]], [[$credit, 50]]);

        $this->postJson('/api/v1/credits/bulk?action=delete', ['ids' => [$credit->hashed_id]])->assertOk();
        $this->deletePayment($payment);

        $deleted_credit = Credit::withTrashed()->findOrFail($credit->id);
        $this->assertTrue((bool) $deleted_credit->is_deleted);
        $this->assertTrue($deleted_credit->trashed());
        $this->assertEquals(50, $deleted_credit->balance);
        $this->assertEquals(0, $deleted_credit->paid_to_date);
        $this->assertClientTotals(150, 0, 0);

        $this->postJson('/api/v1/credits/bulk?action=restore', ['ids' => [$credit->hashed_id]])->assertOk();

        $this->assertClientTotals(150, 0, 50);
        $this->assertFalse((bool) $credit->fresh()->is_deleted);
        $this->assertEquals(50, $credit->fresh()->balance);
    }

    public function testAddingCreditToExistingPaymentUpdatesClientPaidToDate(): void
    {
        $invoice = $this->createInvoice(150);
        $credit = $this->createCredit(50);
        $payment = $this->createPayment(100);

        $this->putJson('/api/v1/payments/' . $payment->hashed_id, [
            'invoices' => [['invoice_id' => $invoice->hashed_id, 'amount' => 150]],
            'credits' => [['credit_id' => $credit->hashed_id, 'amount' => 50]],
        ])->assertOk();

        $this->assertEquals(0, $invoice->fresh()->balance);
        $this->assertClientTotals(0, 150, 0);
    }

    public function testDeletingExistingPaymentAfterAddingCreditRestoresClientTotals(): void
    {
        $invoice = $this->createInvoice(150);
        $credit = $this->createCredit(50);
        $payment = $this->createPayment(100);

        $this->putJson('/api/v1/payments/' . $payment->hashed_id, [
            'invoices' => [['invoice_id' => $invoice->hashed_id, 'amount' => 150]],
            'credits' => [['credit_id' => $credit->hashed_id, 'amount' => 50]],
        ])->assertOk();
        $this->deletePayment($payment);

        $this->assertClientTotals(150, 0, 50);
        $this->assertEquals(150, $invoice->fresh()->balance);
        $this->assertEquals(50, $credit->fresh()->balance);
    }

    public function testPartialRefundThenPaymentDeletionRestoresAllBalances(): void
    {
        $invoice = $this->createInvoice(150);
        $credit = $this->createCredit(50);
        $payment = $this->createPayment(100, [[$invoice, 150]], [[$credit, 50]]);

        $this->postJson('/api/v1/payments/refund', [
            'id' => $payment->hashed_id,
            'amount' => 25,
            'invoices' => [['invoice_id' => $invoice->hashed_id, 'amount' => 25]],
            'date' => '2026-12-02',
            'gateway_refund' => false,
            'email_receipt' => false,
        ])->assertOk();

        $this->assertClientTotals(25, 125, 25);
        $this->deletePayment($payment);

        $this->assertClientTotals(150, 0, 50);
        $this->assertEquals(150, $invoice->fresh()->balance);
        $this->assertEquals(0, $invoice->fresh()->paid_to_date);
        $this->assertEquals(50, $credit->fresh()->balance);
        $this->assertEquals(0, $credit->fresh()->paid_to_date);
    }

    public function testDeletedInvoicePreventsPaymentDeletionWithoutChangingAccounting(): void
    {
        $invoice_a = $this->createInvoice(100);
        $invoice_b = $this->createInvoice(100);
        $credit = $this->createCredit(50);
        $payment = $this->createPayment(150, [[$invoice_a, 100], [$invoice_b, 100]], [[$credit, 50]]);

        $this->postJson('/api/v1/invoices/bulk?action=delete', ['ids' => [$invoice_a->hashed_id]])->assertOk();
        $before = $this->accountingState();

        $this->withExceptionHandling()
            ->postJson('/api/v1/payments/bulk?action=delete', ['ids' => [$payment->hashed_id]])
            ->assertUnprocessable();

        $this->assertEquals($before, $this->accountingState());
    }

    public function testDeletingPaymentAfterLegacyInvoiceReversalClearsPaidToDate(): void
    {
        $invoice = $this->createInvoice(150);
        $credit = $this->createCredit(50);
        $payment = $this->createPayment(100, [[$invoice, 150]], [[$credit, 50]]);

        // Exercise the legacy service directly; bulk reverse is not a supported API action.
        $invoice->fresh()->service()->handleReversal()->save();
        $this->assertEquals(Invoice::STATUS_REVERSED, $invoice->fresh()->status_id);
        $this->deletePayment($payment);

        $this->assertClientTotals(0, 0, 50);
    }

    public function testPaidToDateRecalculationPreservesUnappliedPayments(): void
    {
        $this->createPayment(100);
        $this->assertClientTotals(0, 100, 0);

        $this->client->fresh()->service()->calculatePaidToDate();

        $this->assertClientTotals(0, 100, 0);
    }

    public function testReusingCreditOnOnePaymentPreservesEarlierAllocationAmounts(): void
    {
        $invoice_a = $this->createInvoice(100);
        $invoice_b = $this->createInvoice(40);
        $credit = $this->createCredit(60);
        $payment = $this->createPayment(80, [[$invoice_a, 100]], [[$credit, 20]]);
        $first_application = $payment->paymentables()
            ->where('paymentable_type', Credit::class)
            ->where('paymentable_id', $credit->id)
            ->firstOrFail();

        $this->putJson('/api/v1/payments/' . $payment->hashed_id, [
            'invoices' => [['invoice_id' => $invoice_b->hashed_id, 'amount' => 40]],
            'credits' => [['credit_id' => $credit->hashed_id, 'amount' => 40]],
        ])->assertOk();

        $this->assertEquals(20, $first_application->fresh()->amount, 'A new credit allocation must preserve the earlier $20 allocation.');
        $this->assertEquals([20, 40], $payment->paymentables()
            ->where('paymentable_type', Credit::class)
            ->where('paymentable_id', $credit->id)
            ->orderBy('id')
            ->pluck('amount')
            ->all());
        $this->assertEquals(60, $credit->fresh()->paid_to_date);
        $this->assertClientTotals(0, 140, 0);
    }

    public function testDeletingPaymentWithRepeatedCreditAllocationsRestoresCredit(): void
    {
        $invoice_a = $this->createInvoice(100);
        $invoice_b = $this->createInvoice(40);
        $credit = $this->createCredit(60);
        $payment = $this->createPayment(80, [[$invoice_a, 100]], [[$credit, 20]]);

        $this->putJson('/api/v1/payments/' . $payment->hashed_id, [
            'invoices' => [['invoice_id' => $invoice_b->hashed_id, 'amount' => 40]],
            'credits' => [['credit_id' => $credit->hashed_id, 'amount' => 40]],
        ])->assertOk();
        $this->deletePayment($payment);

        $this->assertEquals(60, $credit->fresh()->balance, 'Both credit allocations must be returned to the credit document.');
        $this->assertEquals(0, $credit->fresh()->paid_to_date);
        $this->assertClientTotals(140, 0, 60);
        $this->assertEquals(100, $invoice_a->fresh()->balance);
        $this->assertEquals(40, $invoice_b->fresh()->balance);
    }

    public function testDeletingPaymentWithRepeatedInvoiceAllocationsRestoresBalances(): void
    {
        $invoice = $this->createInvoice(100);
        $credit = $this->createCredit(50);
        $payment = $this->createPayment(50, [[$invoice, 50]], [[$credit, 25]]);

        $this->putJson('/api/v1/payments/' . $payment->hashed_id, [
            'invoices' => [['invoice_id' => $invoice->hashed_id, 'amount' => 50]],
            'credits' => [['credit_id' => $credit->hashed_id, 'amount' => 25]],
        ])->assertOk();
        $this->deletePayment($payment);

        $this->assertEquals(100, $invoice->fresh()->balance);
        $this->assertEquals(0, $invoice->fresh()->paid_to_date);
        $this->assertEquals(50, $credit->fresh()->balance);
        $this->assertEquals(0, $credit->fresh()->paid_to_date);
        $this->assertClientTotals(100, 0, 50);
    }

    public function testCreditBalanceAdjustmentsUseLatestClientState(): void
    {
        $this->createCredit(100);
        $client_a = $this->client->fresh();
        $client_b = $this->client->fresh();

        // Two stale models force the lost-update interleaving without concurrent processes.
        $client_a->service()->adjustCreditBalance(-30)->save();
        $client_b->service()->adjustCreditBalance(-20)->save();

        $this->assertClientTotals(0, 0, 50);
    }

    public function testDeletingLinkedCreditCapsTotalRefundAcrossPayments(): void
    {
        $invoice = $this->createInvoice(150);
        $payment_a = $this->createPayment(75, [[$invoice, 75]]);
        $payment_b = $this->createPayment(75, [[$invoice, 75]]);

        $response = $this->postJson('/api/v1/credits', [
            'client_id' => $this->client->hashed_id,
            'invoice_id' => $invoice->hashed_id,
            'line_items' => [['quantity' => 1, 'cost' => 100, 'product_key' => 'credit']],
            'is_amount_discount' => true,
        ])->assertOk();
        $credit = Credit::findOrFail($this->decodePrimaryKey($response->json('data.id')));
        $this->assertClientTotals(0, 50, 100);

        $this->postJson('/api/v1/credits/bulk?action=delete', ['ids' => [$credit->hashed_id]])->assertOk();

        $this->assertEquals(100, $payment_a->fresh()->refunded + $payment_b->fresh()->refunded, 'Refunds across all source payments must share the $100 credit budget.');
        $this->assertLessThanOrEqual($payment_a->amount, $payment_a->fresh()->refunded);
        $this->assertLessThanOrEqual($payment_b->amount, $payment_b->fresh()->refunded);
        $this->assertClientTotals(0, 50, 0);
    }

    public function testRepeatedInvoiceDeletionDoesNotChangeAccounting(): void
    {
        $invoice = $this->createInvoice(150);
        $credit = $this->createCredit(50);
        $this->createPayment(50, [[$invoice, 100]], [[$credit, 50]]);

        $this->postJson('/api/v1/invoices/bulk?action=delete', ['ids' => [$invoice->hashed_id]])->assertOk();
        $before = $this->accountingState();

        $this->withExceptionHandling()
            ->postJson('/api/v1/invoices/bulk?action=delete', ['ids' => [$invoice->hashed_id]])
            ->assertUnprocessable();

        $this->assertEquals($before, $this->accountingState());
    }

    public function testRejectedRefundAgainstDeletedInvoiceDoesNotChangeAccounting(): void
    {
        $invoice_a = $this->createInvoice(100);
        $invoice_b = $this->createInvoice(100);
        $credit = $this->createCredit(50);
        $payment = $this->createPayment(150, [[$invoice_a, 100], [$invoice_b, 100]], [[$credit, 50]]);

        $this->postJson('/api/v1/invoices/bulk?action=delete', ['ids' => [$invoice_a->hashed_id]])->assertOk();
        $before = $this->accountingState();

        $response = $this->withExceptionHandling()->postJson('/api/v1/payments/refund', [
            'id' => $payment->hashed_id,
            'amount' => 25,
            'invoices' => [['invoice_id' => $invoice_a->hashed_id, 'amount' => 25]],
            'date' => '2026-12-02',
            'gateway_refund' => false,
            'email_receipt' => false,
        ]);

        $this->assertGreaterThanOrEqual(400, $response->getStatusCode(), 'The deleted invoice refund must be rejected.');
        $this->assertEquals(0, $credit->fresh()->balance, 'Rejecting a refund must not return usable credit.');
        $this->assertClientTotals(0, 100, 0);
        $this->assertEquals($before, $this->accountingState());
    }

    public function testBalanceRecalculationPreservesAnInterleavedPayment(): void
    {
        $invoice = $this->createInvoice(100);
        $interleaved = false;

        // Force a payment after the sum is read and before it is written to the client.
        // This demonstrates a stale aggregate; it is not a concurrent database test.
        DB::listen(function (QueryExecuted $query) use ($invoice, &$interleaved) {
            $sql = strtolower(str_replace(['`', '"', '[', ']'], '', $query->sql));

            if (!$interleaved && str_starts_with($sql, 'select sum(balance)') && str_contains($sql, 'from invoices')) {
                $interleaved = true;
                $this->createPayment(50, [[$invoice, 50]]);
            }
        });

        $this->client->fresh()->service()->calculateBalance();

        $this->assertTrue($interleaved, 'The payment must run between the aggregate read and client update.');
        $this->assertEquals(50, $invoice->fresh()->balance);
        $this->assertClientTotals(50, 50, 0);
    }

    public function testCheckDataSelectsClientWithUncountedCreditPayments(): void
    {
        $invoice = $this->createInvoice(150);
        $credit = $this->createCredit(50);
        $this->createPayment(100, [[$invoice, 150]], [[$credit, 50]]);

        // Reproduce the missing-credit total independently of the allocation fix.
        $this->client->forceFill(['paid_to_date' => 100])->saveQuietly();

        $clients = $this->paidToDateCandidates();

        $this->assertCount(1, $clients);
        $this->assertTrue($clients->contains('client_id', $this->client->id), 'A total equal to cash alone must not hide missing credit usage.');
    }

    public function testCheckDataSelectsClientWithDriftAfterAllPaymentsAreDeleted(): void
    {
        $invoice = $this->createInvoice(150);
        $credit = $this->createCredit(50);
        $payment = $this->createPayment(100, [[$invoice, 150]], [[$credit, 50]]);
        $this->deletePayment($payment);

        // Preserve the reproduced negative-total state after allocation bugs are fixed.
        $this->client->forceFill(['paid_to_date' => -50])->saveQuietly();
        $this->assertFalse(Payment::withTrashed()->where('client_id', $this->client->id)->where('is_deleted', false)->exists());

        $clients = $this->paidToDateCandidates();

        $this->assertCount(1, $clients);
        $this->assertTrue($clients->contains('client_id', $this->client->id), 'Clients without surviving payments must still be checked for paid-to-date drift.');
    }

    public function testPaymentDeletionIsIdempotentAndRetainsOriginalApplications(): void
    {
        $invoice = $this->createInvoice(150);
        $credit = $this->createCredit(50);
        $payment = $this->createPayment(100, [[$invoice, 150]], [[$credit, 50]]);
        $this->deletePayment($payment);
        $before = $this->accountingState();

        $this->deletePayment($payment);

        $this->assertEquals($before, $this->accountingState());
        $this->assertSame(0, Paymentable::query()->where('payment_id', $payment->id)->count());
        $deleted_payment = Payment::withTrashed()->findOrFail($payment->id);
        $this->assertEquals([150, 50], array_column($deleted_payment->meta->deleted_applications, 'amount'));
        $this->assertSame(0, Paymentable::withTrashed()->where('payment_id', $payment->id)->count());
    }

    public function testPaymentApplicationFailureRollsBackAllAccounting(): void
    {
        $invoice = $this->createInvoice(150);
        $credit = $this->createCredit(50);
        $before = $this->accountingState();
        Paymentable::creating(function (Paymentable $application) {
            if ($application->paymentable_type === Credit::class) {
                throw new \RuntimeException('Simulated credit application failure.');
            }
        });

        $this->withExceptionHandling()->postJson('/api/v1/payments', [
            'client_id' => $this->client->hashed_id,
            'amount' => 100,
            'invoices' => [['invoice_id' => $invoice->hashed_id, 'amount' => 150]],
            'credits' => [['credit_id' => $credit->hashed_id, 'amount' => 50]],
            'idempotency_key' => (string) Str::uuid(),
        ])->assertStatus(500);

        $this->assertEquals($before, $this->accountingState());
    }

    public function testRefundFailureRollsBackReturnedCreditsAndApplications(): void
    {
        $invoice = $this->createInvoice(150);
        $credit = $this->createCredit(50);
        $payment = $this->createPayment(100, [[$invoice, 150]], [[$credit, 50]]);
        $before = $this->accountingState();
        Paymentable::updating(function (Paymentable $application) {
            if ($application->paymentable_type === 'invoices' && $application->refunded > 0) {
                throw new \RuntimeException('Simulated invoice refund failure.');
            }
        });

        $this->withExceptionHandling()->postJson('/api/v1/payments/refund', [
            'id' => $payment->hashed_id,
            'amount' => 25,
            'invoices' => [['invoice_id' => $invoice->hashed_id, 'amount' => 25]],
            'date' => '2026-12-02',
            'gateway_refund' => false,
        ])->assertStatus(500);

        $this->assertEquals($before, $this->accountingState());
    }

    public function testRepeatedRefundMutationDoesNotReturnCreditsTwice(): void
    {
        $invoice = $this->createInvoice(150);
        $credit = $this->createCredit(50);
        $payment = $this->createPayment(100, [[$invoice, 150]], [[$credit, 50]]);
        $data = [
            'amount' => 25,
            'invoices' => [['invoice_id' => $invoice->id, 'amount' => 25]],
            'date' => '2026-12-02',
            'gateway_refund' => false,
            'idempotency_key' => (string) Str::uuid(),
        ];
        $payment->fresh()->service()->refundPayment($data);
        $before = $this->accountingState();
        $payment->fresh()->service()->refundPayment($data);

        $this->assertEquals($before, $this->accountingState());
        $this->assertCount(1, $payment->fresh()->refund_meta);
        $this->assertClientTotals(25, 125, 25);
    }

    public function testRefundSpansRepeatedInvoiceAndCreditApplications(): void
    {
        $invoice = $this->createInvoice(100);
        $credit = $this->createCredit(50);
        $payment = $this->createPayment(50, [[$invoice, 50]], [[$credit, 25]]);
        $this->putJson('/api/v1/payments/' . $payment->hashed_id, [
            'invoices' => [['invoice_id' => $invoice->hashed_id, 'amount' => 50]],
            'credits' => [['credit_id' => $credit->hashed_id, 'amount' => 25]],
        ])->assertOk();

        $this->postJson('/api/v1/payments/refund', [
            'id' => $payment->hashed_id,
            'amount' => 75,
            'invoices' => [['invoice_id' => $invoice->hashed_id, 'amount' => 75]],
            'date' => '2026-12-02',
            'gateway_refund' => false,
        ])->assertOk();

        $this->assertClientTotals(75, 25, 50);
        $this->assertEquals(50, $credit->fresh()->balance);
        $this->assertEquals(0, $credit->fresh()->paid_to_date);
        $this->assertEquals(25, $payment->fresh()->refunded);
        $this->deletePayment($payment);
        $this->assertClientTotals(100, 0, 50);
    }

    public function testReconciliationDoesNotGuessOverwrittenCreditHistory(): void
    {
        $invoice = $this->createInvoice(150);
        $credit = $this->createCredit(50);
        $payment = $this->createPayment(100, [[$invoice, 150]], [[$credit, 50]]);
        $payment->paymentables()->where('paymentable_type', Credit::class)->update(['amount' => 75]);

        $this->client->fresh()->service()->calculatePaidToDate();
        $this->assertClientTotals(0, 150, 0);
        $this->expectException(\LogicException::class);
        $this->client->fresh()->service()->getPaidToDate();
    }

    public function testDeletingNegativeCreditPaymentRestoresItsSignedAmounts(): void
    {
        $credit = $this->createCredit(-50);
        $credit->fresh()->service()->markPaid()->save();
        $payment = Payment::where('client_id', $this->client->id)->firstOrFail();
        $this->assertClientTotals(0, -50, 0);

        $this->deletePayment($payment);

        $this->assertClientTotals(0, 0, -50);
        $this->assertEquals(-50, $credit->fresh()->balance);
        $this->assertEquals(0, $credit->fresh()->paid_to_date);
    }

    #[DataProvider('unallocatedPaymentUpdateProvider')]
    public function testUnallocatedNegativePaymentCanBeUpdatedAndDeleted(array $allocations): void
    {
        $payment = $this->createPayment(-50);
        $this->assertClientTotals(0, -50, 0);

        $this->putJson('/api/v1/payments/' . $payment->hashed_id, $allocations + [
            'private_notes' => 'Updated negative payment',
        ])->assertOk();

        $this->assertEquals('Updated negative payment', $payment->fresh()->private_notes);
        $this->assertEquals(-50, $payment->fresh()->amount);
        $this->assertReconciliationEntryPoint('read', 0, -50, 0);
        $this->deletePayment($payment);
        $this->assertReconciliationEntryPoint('read', 0, 0, 0);
    }

    public static function unallocatedPaymentUpdateProvider(): iterable
    {
        yield 'omitted allocations' => [[]];
        yield 'empty allocations' => [['invoices' => [], 'credits' => []]];
        yield 'null allocations' => [['invoices' => null, 'credits' => null]];
    }

    public function testLinkedCreditDeletionAndRestorationWithRepeatedSourceAllocations(): void
    {
        $invoice = $this->createInvoice(100);
        $payment = $this->createPayment(100, [[$invoice, 50]]);
        $this->putJson('/api/v1/payments/' . $payment->hashed_id, [
            'invoices' => [['invoice_id' => $invoice->hashed_id, 'amount' => 50]],
        ])->assertOk();
        $response = $this->postJson('/api/v1/credits', [
            'client_id' => $this->client->hashed_id,
            'invoice_id' => $invoice->hashed_id,
            'line_items' => [['quantity' => 1, 'cost' => 100]],
            'is_amount_discount' => true,
        ])->assertOk();
        $credit = Credit::findOrFail($this->decodePrimaryKey($response->json('data.id')));

        $this->postJson('/api/v1/credits/bulk?action=delete', ['ids' => [$credit->hashed_id]])->assertOk();
        $this->assertEquals(100, $payment->fresh()->refunded);
        $this->assertEquals(0, $this->client->fresh()->service()->getPaidToDate());

        $this->postJson('/api/v1/credits/bulk?action=restore', ['ids' => [$credit->hashed_id]])->assertOk();
        $this->assertEquals(0, $payment->fresh()->refunded);
        $this->assertEquals(Payment::STATUS_COMPLETED, $payment->fresh()->status_id);
        $this->assertClientTotals(0, 0, 100);
        $this->assertEquals(0, $this->client->fresh()->service()->getPaidToDate());
    }

    public function testThreeDecimalCreditPaymentDeletionPreservesCurrencyPrecision(): void
    {
        $currency = \App\Models\Currency::where('code', 'KWD')->firstOrFail();
        $settings = $this->company->settings;
        $settings->currency_id = (string) $currency->id;
        $this->company->settings = $settings;
        $this->company->saveQuietly();
        $settings = $this->client->settings;
        $settings->currency_id = (string) $currency->id;
        $this->client->settings = $settings;
        $this->client->saveQuietly();
        // Isolate deletion precision from document calculation by using stored amounts.
        $attributes = [
            'company_id' => $this->company->id,
            'user_id' => $this->user->id,
            'client_id' => $this->client->id,
            'amount' => 0.123,
            'balance' => 0.123,
            'paid_to_date' => 0,
            'line_items' => [],
        ];
        $invoice = Invoice::factory()->create($attributes + ['status_id' => Invoice::STATUS_SENT]);
        $credit = Credit::factory()->create($attributes + ['status_id' => Credit::STATUS_SENT]);
        $this->client->forceFill(['balance' => 0.123, 'credit_balance' => 0.123])->saveQuietly();
        $this->assertEquals(3, $credit->fresh()->client->currency()->precision);
        $this->assertEquals(0.123, $invoice->fresh()->amount);
        $this->assertEquals(0.123, $credit->fresh()->balance);
        $payment = $this->createPayment(0, [[$invoice, 0.123]], [[$credit, 0.123]]);

        $this->deletePayment($payment);

        $this->assertClientTotals(0.123, 0, 0.123);
        $this->assertEquals(0.123, $invoice->fresh()->balance);
        $this->assertEquals(0.123, $credit->fresh()->balance);
        $this->assertEquals(0, $credit->fresh()->paid_to_date);
    }

    /** Each endpoint is checked independently so a failed read cannot hide a repair failure. */
    #[DataProvider('linkedCreditLifecycleProvider')]
    public function testLinkedCreditLifecycleReconciliation(
        array $source_allocations,
        float $credit_amount,
        array $actions,
        float $expected_paid_to_date,
        float $expected_credit_balance,
        string $entry_point,
        float $prior_refund,
    ): void {
        $invoice_amount = max(100, array_sum(array_map('array_sum', $source_allocations)));
        $invoice = $this->createInvoice($invoice_amount);
        $payments = [];

        foreach ($source_allocations as $allocations) {
            $payment = $this->createPayment(array_sum($allocations), [[$invoice, $allocations[0]]]);
            foreach (array_slice($allocations, 1) as $amount) {
                $this->putJson('/api/v1/payments/' . $payment->hashed_id, [
                    'invoices' => [['invoice_id' => $invoice->hashed_id, 'amount' => $amount]],
                ])->assertOk();
            }
            $payments[] = $payment;
        }

        if ($prior_refund > 0) {
            $this->refundInvoicePayment($payments[0], $invoice, $prior_refund);
        }

        $credit = $this->createLinkedCredit($invoice, $credit_amount);
        foreach ($actions as $action) {
            if (str_starts_with($action, 'delete_payment:')) {
                $this->deletePayment($payments[(int) substr($action, strlen('delete_payment:'))]);
            } else {
                $this->postJson('/api/v1/credits/bulk?action=' . $action, ['ids' => [$credit->hashed_id]])->assertOk();
            }
        }

        $this->assertReconciliationEntryPoint($entry_point, 0, $expected_paid_to_date, $expected_credit_balance);
    }

    public static function linkedCreditLifecycleProvider(): iterable
    {
        // Expectations are explicit lifecycle outcomes, not sums calculated from the implementation.
        $scenarios = [
            'live linked credit' => [[[100]], 100, [], 0, 100],
            'deleted credit with live source' => [[[100]], 100, ['delete'], 0, 0],
            'credit restored while source remains live' => [[[100]], 100, ['delete', 'restore'], 0, 100],
            'credit deleted before source' => [[[100]], 100, ['delete', 'delete_payment:0'], 0, 0],
            'source deleted with credit still active' => [[[100]], 100, ['delete_payment:0'], -100, 100],
            'credit restored after source deletion' => [[[100]], 100, ['delete', 'delete_payment:0', 'restore'], -100, 100],
            'credit restoration repeated after source deletion' => [[[100]], 100, ['delete', 'delete_payment:0', 'restore', 'restore'], -100, 100],
            'source deletion repeated' => [[[100]], 100, ['delete', 'delete_payment:0', 'delete_payment:0'], 0, 0],
            'credit deleted twice before source' => [[[100]], 100, ['delete', 'delete', 'delete_payment:0'], 0, 0],
            'credit cancelled again after restoration' => [[[100]], 100, ['delete', 'restore', 'delete', 'delete_payment:0'], 0, 0],
            'credit restored before source deletion' => [[[100]], 100, ['delete', 'restore', 'delete_payment:0'], -100, 100],
            'split sources with first deleted' => [[[40], [60]], 100, ['delete', 'delete_payment:0'], 0, 0],
            'split sources with second deleted' => [[[40], [60]], 100, ['delete', 'delete_payment:1'], 0, 0],
            'split sources deleted in order' => [[[40], [60]], 100, ['delete', 'delete_payment:0', 'delete_payment:1'], 0, 0],
            'split sources deleted in reverse order' => [[[40], [60]], 100, ['delete', 'delete_payment:1', 'delete_payment:0'], 0, 0],
            'restore with one cancelled source deleted' => [[[40], [60]], 100, ['delete', 'delete_payment:0', 'restore'], -40, 100],
            'restore before deleting one source' => [[[40], [60]], 100, ['delete', 'restore', 'delete_payment:0'], -40, 100],
            'partial credit and source deleted' => [[[100]], 60, ['delete', 'delete_payment:0'], 0, 0],
            'partial cancellation with fully refunded source deleted' => [[[40], [60]], 60, ['delete', 'delete_payment:0'], 40, 0],
            'partial cancellation with remaining cash source deleted' => [[[40], [60]], 60, ['delete', 'delete_payment:1'], 0, 0],
            'partial cancellation with both sources deleted' => [[[40], [60]], 60, ['delete', 'delete_payment:1', 'delete_payment:0'], 0, 0],
            'repeated invoice applications on one source' => [[[40, 60]], 100, ['delete', 'delete_payment:0'], 0, 0],
            'partial cancellation across repeated applications' => [[[40, 60]], 60, ['delete', 'delete_payment:0'], 0, 0],
            'three sources with two deleted' => [[[25], [25], [50]], 100, ['delete', 'delete_payment:0', 'delete_payment:1'], 0, 0],
            'restore with two cancelled sources deleted' => [[[25], [25], [50]], 100, ['delete', 'delete_payment:0', 'delete_payment:1', 'restore'], -50, 100],
            'fractional cancellation' => [[[100.23]], 100.23, ['delete', 'delete_payment:0'], 0, 0],
            'partially paid invoice converted to credit' => [[[75]], 75, ['delete', 'delete_payment:0'], 0, 0],
            'cash refund before linked credit issued' => [[[100]], 75, ['delete', 'delete_payment:0'], 0, 0, 25],
        ];

        foreach ($scenarios as $name => $scenario) {
            foreach (['read', 'repair', 'scan'] as $entry_point) {
                yield $name . ' / ' . $entry_point => [
                    $scenario[0], $scenario[1], $scenario[2], $scenario[3], $scenario[4],
                    $entry_point, $scenario[5] ?? 0,
                ];
            }
        }
    }

    #[DataProvider('usedLinkedCreditProvider')]
    public function testUsedLinkedCreditReconciliationAfterSourceDeletion(
        float $used_amount,
        bool $delete_consumption,
        string $entry_point,
    ): void {
        $invoice = $this->createInvoice(100);
        $source_payment = $this->createPayment(100, [[$invoice, 100]]);
        $credit = $this->createLinkedCredit($invoice, 100);
        $purchase = $this->createInvoice($used_amount);
        $consumption = $this->createPayment(0, [[$purchase, $used_amount]], [[$credit, $used_amount]]);

        $this->postJson('/api/v1/credits/bulk?action=delete', ['ids' => [$credit->hashed_id]])->assertOk();
        $this->deletePayment($source_payment);

        if ($delete_consumption) {
            $this->deletePayment($consumption);
        }

        $this->assertReconciliationEntryPoint(
            $entry_point,
            $delete_consumption ? $used_amount : 0,
            $delete_consumption ? -$used_amount : 0,
            0,
        );
    }

    public static function usedLinkedCreditProvider(): iterable
    {
        foreach ([25, 100] as $used_amount) {
            foreach ([false, true] as $delete_consumption) {
                foreach (['read', 'repair', 'scan'] as $entry_point) {
                    yield "used {$used_amount} / " . ($delete_consumption ? 'consumption deleted' : 'consumption retained') . " / {$entry_point}" => [
                        $used_amount, $delete_consumption, $entry_point,
                    ];
                }
            }
        }
    }

    #[DataProvider('linkedCreditCashRefundProvider')]
    public function testCashRefundOfUncreditedAmountPreservesLinkedCredit(
        float $refund_amount,
        bool $delete_credit,
        bool $delete_payment,
    ): void {
        $invoice = $this->createInvoice(100);
        $payment = $this->createPayment(100, [[$invoice, 100]]);
        $credit = $this->createLinkedCredit($invoice, 60);
        if ($delete_credit) {
            $this->postJson('/api/v1/credits/bulk?action=delete', ['ids' => [$credit->hashed_id]])->assertOk();
        }

        // The remaining 40 of cash was never credited and can be refunded independently.
        $this->refundInvoicePayment($payment, $invoice, $refund_amount);
        if ($delete_payment) {
            $this->deletePayment($payment);
        }

        $expected_paid_to_date = $delete_payment ? ($delete_credit ? 0 : -60) : 40 - $refund_amount;
        $client = $this->client->fresh();
        $credit = $credit->fresh();
        $this->assertEquals([
            'credit_balance' => 60, 'credit_paid_to_date' => 0,
            'client_balance' => 0, 'client_paid_to_date' => $expected_paid_to_date,
            'client_credit_balance' => $delete_credit ? 0 : 60,
        ], [
            'credit_balance' => $credit->balance, 'credit_paid_to_date' => $credit->paid_to_date,
            'client_balance' => $client->balance, 'client_paid_to_date' => $client->paid_to_date,
            'client_credit_balance' => $client->credit_balance,
        ], 'Refunding uncredited cash must preserve the linked credit and update the cash contribution.');
        $this->assertReconciliationEntryPoint('read', 0, $expected_paid_to_date, $delete_credit ? 0 : 60);
    }

    public static function linkedCreditCashRefundProvider(): iterable
    {
        foreach ([10, 40] as $refund_amount) {
            foreach ([false, true] as $delete_credit) {
                foreach ([false, true] as $delete_payment) {
                    yield "refund {$refund_amount} / " . ($delete_credit ? 'credit deleted' : 'credit active') . ' / ' . ($delete_payment ? 'payment deleted' : 'payment retained') => [
                        $refund_amount, $delete_credit, $delete_payment,
                    ];
                }
            }
        }
    }

    #[DataProvider('storedCurrencyCancellationProvider')]
    public function testStoredCurrencyPrecisionSurvivesLinkedCreditCancellation(string $currency_code, float $amount, string $entry_point): void
    {
        $currency = \App\Models\Currency::where('code', $currency_code)->firstOrFail();
        foreach ([$this->company, $this->client] as $entity) {
            $settings = $entity->settings;
            $settings->currency_id = (string) $currency->id;
            $entity->settings = $settings;
            $entity->saveQuietly();
        }

        // Stored fixtures isolate accounting precision from the existing InvoiceSum creation path.
        $attributes = [
            'company_id' => $this->company->id, 'user_id' => $this->user->id,
            'client_id' => $this->client->id, 'amount' => $amount, 'balance' => $amount,
            'paid_to_date' => 0, 'status_id' => Invoice::STATUS_SENT, 'line_items' => [],
        ];
        $invoice = Invoice::factory()->create($attributes);
        $this->client->forceFill(['balance' => $amount])->saveQuietly();
        $payment = $this->createPayment($amount, [[$invoice, $amount]]);
        Credit::factory()->create($attributes + ['invoice_id' => $invoice->id]);
        $credit = Credit::where('client_id', $this->client->id)->firstOrFail();
        $this->client->fresh()->service()->updatePaidToDate(-$amount)->adjustCreditBalance($amount)->save();
        $invoice->forceFill(['status_id' => Invoice::STATUS_REVERSED])->saveQuietly();

        $this->postJson('/api/v1/credits/bulk?action=delete', ['ids' => [$credit->hashed_id]])->assertOk();
        $this->deletePayment($payment);

        $this->assertReconciliationEntryPoint($entry_point, 0, 0, 0);
    }

    public static function storedCurrencyCancellationProvider(): iterable
    {
        foreach (['JPY' => 100, 'KWD' => 0.123] as $currency_code => $amount) {
            foreach (['read', 'repair', 'scan'] as $entry_point) {
                yield "{$currency_code} / {$entry_point}" => [$currency_code, $amount, $entry_point];
            }
        }
    }

    #[DataProvider('cashRedemptionProvider')]
    public function testCashRefundRedeemsOnlyTheNecessaryUnusedLinkedCredit(
        float $credit_amount,
        float $used_amount,
        float $refund_amount,
        float $remaining_credit,
        float $expected_paid_to_date,
        bool $delete_source,
    ): void {
        $invoice = $this->createInvoice(100);
        $source = $this->createPayment(100, [[$invoice, 100]]);
        $credit = $this->createLinkedCredit($invoice, $credit_amount);
        if ($used_amount > 0) {
            $purchase = $this->createInvoice($used_amount);
            $this->createPayment(0, [[$purchase, $used_amount]], [[$credit, $used_amount]]);
        }

        $this->refundInvoicePayment($source, $invoice, $refund_amount);
        if ($delete_source) {
            $this->deletePayment($source);
        }

        $this->assertEquals($remaining_credit, $credit->fresh()->balance, 'A cash redemption must leave the unused portion of the credit available.');
        $this->assertEquals($credit_amount - $remaining_credit, $credit->fresh()->paid_to_date);
        $expected_paid_to_date -= $delete_source ? 100 - $refund_amount : 0;
        $this->assertReconciliationEntryPoint('read', 0, $expected_paid_to_date, $remaining_credit);
        $this->assertReconciliationEntryPoint('repair', 0, $expected_paid_to_date, $remaining_credit);
        $this->assertReconciliationEntryPoint('scan', 0, $expected_paid_to_date, $remaining_credit);
    }

    public static function cashRedemptionProvider(): iterable
    {
        $scenarios = [
            'full credit partially redeemed for cash' => [100, 0, 25, 75, 0],
            'full credit entirely redeemed for cash' => [100, 0, 100, 0, 0],
            'cash surplus refunded before credit redemption' => [60, 0, 50, 50, 0],
            'partial credit entirely redeemed for cash' => [60, 0, 100, 0, 0],
            'used credit partially redeemed for cash' => [100, 25, 25, 50, 25],
            'all unused credit redeemed for cash' => [100, 25, 75, 0, 25],
            'cash surplus and part of unused credit refunded' => [60, 25, 50, 25, 25],
            'cash surplus and all unused credit refunded' => [60, 25, 75, 0, 25],
        ];
        foreach ($scenarios as $name => $scenario) {
            foreach ([false, true] as $delete_source) {
                yield $name . ' / ' . ($delete_source ? 'source deleted' : 'source retained') => [...$scenario, $delete_source];
            }
        }
    }

    #[DataProvider('spentCreditCashRefundProvider')]
    public function testCashRefundCannotAlsoReturnValueAlreadySpentThroughLinkedCredit(float $credit_amount, float $used_amount, float $refund_amount): void
    {
        $invoice = $this->createInvoice(100);
        $source = $this->createPayment(100, [[$invoice, 100]]);
        $credit = $this->createLinkedCredit($invoice, $credit_amount);
        $purchase = $this->createInvoice($used_amount);
        $this->createPayment(0, [[$purchase, $used_amount]], [[$credit, $used_amount]]);
        $before = $this->accountingState();

        $this->withExceptionHandling()->postJson('/api/v1/payments/refund', [
            'id' => $source->hashed_id,
            'amount' => $refund_amount,
            'invoices' => [['invoice_id' => $invoice->hashed_id, 'amount' => $refund_amount]],
            'date' => '2026-12-02', 'gateway_refund' => false, 'email_receipt' => false,
        ])->assertUnprocessable();

        $this->assertEquals($before, $this->accountingState(), 'Rejecting an over-redemption must preserve both invoices, the credit and all payments.');
    }

    public static function spentCreditCashRefundProvider(): iterable
    {
        yield 'one more than the unused credit' => [100, 25, 76];
        yield 'full cash refund after partial credit spending' => [100, 25, 100];
        yield 'fully spent credit has no redeemable cash' => [100, 100, 1];
        yield 'partial note with insufficient unused credit' => [60, 25, 76];
        yield 'only uncredited cash remains after full credit spending' => [60, 60, 41];
    }

    #[DataProvider('sequentialCashRedemptionProvider')]
    public function testSequentialSourceRefundsShareOneUnusedCreditBudget(
        float $used_amount,
        float $first_refund,
        float $second_refund,
        float $remaining_credit,
        float $expected_paid_to_date,
        bool $delete_sources,
        bool $reject_second,
    ): void {
        $invoice = $this->createInvoice(100);
        $first_source = $this->createPayment(40, [[$invoice, 40]]);
        $second_source = $this->createPayment(60, [[$invoice, 60]]);
        $credit = $this->createLinkedCredit($invoice, 60);
        if ($used_amount > 0) {
            $purchase = $this->createInvoice($used_amount);
            $this->createPayment(0, [[$purchase, $used_amount]], [[$credit, $used_amount]]);
        }

        $this->refundInvoicePayment($first_source, $invoice, $first_refund);
        if ($reject_second) {
            $before = $this->accountingState();
            $this->withExceptionHandling()->postJson('/api/v1/payments/refund', [
                'id' => $second_source->hashed_id,
                'amount' => $second_refund,
                'invoices' => [['invoice_id' => $invoice->hashed_id, 'amount' => $second_refund]],
                'date' => '2026-12-02', 'gateway_refund' => false, 'email_receipt' => false,
            ])->assertUnprocessable();
            $this->assertEquals($before, $this->accountingState());

            return;
        }
        $this->refundInvoicePayment($second_source, $invoice, $second_refund);
        if ($delete_sources) {
            $this->deletePayment($first_source);
            $this->deletePayment($second_source);
        }

        $this->assertEquals($remaining_credit, $credit->fresh()->balance);
        $this->assertReconciliationEntryPoint('read', 0, $expected_paid_to_date, $remaining_credit);
        $this->assertReconciliationEntryPoint('repair', 0, $expected_paid_to_date, $remaining_credit);
        $this->assertReconciliationEntryPoint('scan', 0, $expected_paid_to_date, $remaining_credit);
    }

    public static function sequentialCashRedemptionProvider(): iterable
    {
        yield 'surplus then partial credit redemption' => [0, 40, 25, 35, 0, false, false];
        yield 'partial credit redemption followed by source deletion' => [0, 40, 25, 35, -35, true, false];
        yield 'surplus is shared across sources' => [0, 10, 50, 40, 0, false, false];
        yield 'shared surplus followed by source deletion' => [0, 10, 50, 40, -40, true, false];
        yield 'entire unused credit redeemed across sources' => [0, 40, 60, 0, 0, false, false];
        yield 'spent credit retained after surplus and unused credit returned' => [25, 40, 35, 0, 25, false, false];
        yield 'second refund cannot return value spent through credit' => [25, 40, 36, 0, 25, false, true];
    }

    public function testRestoringPartiallyUsedLinkedCreditAfterSourceDeletionAdjustsPaidToDate(): void
    {
        $invoice = $this->createInvoice(100);
        $payment = $this->createPayment(100, [[$invoice, 100]]);
        $credit = $this->createLinkedCredit($invoice, 100);
        $purchase = $this->createInvoice(25);
        $this->createPayment(0, [[$purchase, 25]], [[$credit, 25]]);

        $this->postJson('/api/v1/credits/bulk?action=delete', ['ids' => [$credit->hashed_id]])->assertOk();
        $this->deletePayment($payment);
        $this->postJson('/api/v1/credits/bulk?action=restore', ['ids' => [$credit->hashed_id]])->assertOk();

        // Restoring the credit does not restore the deleted source cash receipt.
        $this->assertClientTotals(0, -75, 75);
        $this->assertEquals(-75, $this->client->fresh()->service()->getPaidToDate());
    }

    #[DataProvider('archivedEvidenceProvider')]
    public function testArchivedCancellationEvidenceIsValidatedWithoutGuessing(string $variation, bool $must_refuse): void
    {
        $invoice = $this->createInvoice(100);
        $payment = $this->createPayment(100, [[$invoice, 100]]);
        $credit = $this->createLinkedCredit($invoice, 100);
        $this->postJson('/api/v1/credits/bulk?action=delete', ['ids' => [$credit->hashed_id]])->assertOk();
        $this->deletePayment($payment);
        $deleted_payment = Payment::withTrashed()->findOrFail($payment->id);
        $meta = $deleted_payment->meta;
        $rows = json_decode(json_encode($meta->deleted_applications), true);
        $marker_index = null;
        foreach ($rows as $index => $row) {
            if ($row['paymentable_type'] === Credit::class && $row['amount'] == 0 && $row['refunded'] > 0) {
                $marker_index = $index;
                break;
            }
        }
        $this->assertNotNull($marker_index, 'The fixture must contain the original cancellation evidence.');

        switch ($variation) {
            case 'missing':
                $rows = null;
                break;
            case 'empty':
                $rows = [];
                break;
            case 'malformed':
                $rows = ['not an application record'];
                break;
            case 'foreign credit':
                $other_client = Client::factory()->create(['company_id' => $this->company->id, 'user_id' => $this->user->id]);
                $other_credit = Credit::factory()->create([
                    'company_id' => $this->company->id, 'user_id' => $this->user->id,
                    'client_id' => $other_client->id, 'amount' => 100, 'balance' => 100,
                    'paid_to_date' => 0, 'status_id' => Credit::STATUS_SENT,
                ]);
                $rows[$marker_index]['paymentable_id'] = $other_credit->id;
                break;
            case 'wrong payment':
                $rows[$marker_index]['payment_id'] = $payment->id + 100000000;
                break;
            case 'negative cancellation':
                $rows[$marker_index]['refunded'] = -100;
                break;
            case 'non-finite cancellation':
                $rows[$marker_index]['refunded'] = '1e999';
                break;
            case 'duplicate':
                $rows[] = $rows[$marker_index];
                break;
            case 'duplicate source application':
                $rows[] = $rows[0];
                break;
            case 'conflicting duplicate':
                $duplicate = $rows[$marker_index];
                $duplicate['refunded'] = 200;
                $rows[] = $duplicate;
                break;
            case 'unrelated invoice refund':
                $rows[] = [
                    'id' => 100000000, 'payment_id' => $payment->id,
                    'paymentable_type' => 'invoices', 'paymentable_id' => $invoice->id,
                    'amount' => 0, 'refunded' => 999,
                ];
                break;
            case 'legacy untyped archive':
                unset($meta->credit_cancellations);
                break;
            case 'malformed origin':
                $meta->credit_cancellations = 'invalid origin map';
                break;
            case 'unknown origin':
                $meta->credit_cancellations->{(string) $rows[$marker_index]['id']}->reason = 'unknown';
                break;
            case 'wrong origin credit':
                $meta->credit_cancellations->{(string) $rows[$marker_index]['id']}->credit_id = $credit->id + 100000000;
                break;
            case 'invalid reversal state':
                $meta->credit_cancellations->{(string) $rows[$marker_index]['id']}->reversed = 'false';
                break;
        }

        $meta->deleted_applications = $rows;
        $deleted_payment->meta = $meta;
        $deleted_payment->saveQuietly();
        $before = $this->accountingState();
        $archive_before = json_encode($deleted_payment->fresh()->meta);
        $this->client->fresh()->service()->calculatePaidToDate();
        $this->assertEquals($before, $this->accountingState(), 'Reconciliation must preserve correct totals when evidence is ambiguous or duplicated.');
        $this->assertSame($archive_before, json_encode($deleted_payment->fresh()->meta));

        if ($must_refuse) {
            $this->expectException(\LogicException::class);
        }
        $this->assertEquals(0, $this->client->fresh()->service()->getPaidToDate());
    }

    public static function archivedEvidenceProvider(): iterable
    {
        foreach (['missing', 'empty', 'malformed', 'foreign credit', 'wrong payment', 'negative cancellation', 'non-finite cancellation', 'conflicting duplicate',
            'malformed origin', 'unknown origin', 'wrong origin credit', 'invalid reversal state'] as $variation) {
            yield $variation => [$variation, true];
        }
        yield 'identical duplicate counted once' => ['duplicate', false];
        yield 'identical source application counted once' => ['duplicate source application', false];
        yield 'invoice rows are not credit cancellation' => ['unrelated invoice refund', false];
        yield 'complete legacy archive without origin metadata' => ['legacy untyped archive', false];
    }

    #[DataProvider('incompleteCancellationHistoryProvider')]
    public function testIncompleteCancellationHistoryIsRejectedWithoutChangingAccounting(
        string $variation,
        bool $delete_second_source,
        string $entry_point,
        float $source_amount,
    ): void {
        $invoice = $this->createInvoice(100);
        $first_source = $this->createPayment($source_amount, [[$invoice, 40]]);
        $second_source = $this->createPayment(60, [[$invoice, 60]]);
        $credit = $this->createLinkedCredit($invoice, 100);
        $this->postJson('/api/v1/credits/bulk?action=delete', ['ids' => [$credit->hashed_id]])->assertOk();
        $this->deletePayment($first_source);
        if ($delete_second_source) {
            $this->deletePayment($second_source);
        }
        $this->assertClientTotals(0, 0, 0);

        $legacy_payment = Payment::withTrashed()->findOrFail($first_source->id);
        $meta = $legacy_payment->meta;
        unset($meta->credit_cancellations);
        if ($variation === 'missing archive') {
            unset($meta->deleted_applications);
        } elseif ($variation === 'empty archive') {
            $meta->deleted_applications = [];
        } elseif ($variation === 'missing cancellation') {
            $meta->deleted_applications = array_values(array_filter($meta->deleted_applications,
                fn ($row) => $row->paymentable_type !== Credit::class));
        } elseif ($variation === 'missing source application') {
            $meta->deleted_applications = array_values(array_filter($meta->deleted_applications,
                fn ($row) => $row->paymentable_type !== 'invoices'));
        } else {
            foreach ($meta->deleted_applications as $row) {
                if ($row->paymentable_type === Credit::class && $row->amount == 0) {
                    $row->refunded = $variation === 'understated cancellation' ? 20 : 60;
                }
            }
        }
        $legacy_payment->meta = $meta;
        $legacy_payment->saveQuietly();
        $before = $this->accountingState();
        $archive_before = json_encode($legacy_payment->fresh()->meta);

        if ($entry_point === 'repair') {
            $this->client->fresh()->service()->calculatePaidToDate();
        } elseif ($entry_point === 'scan') {
            $this->assertCount(0, $this->paidToDateCandidates(), 'Ambiguous history must not produce a repair candidate.');
        } else {
            try {
                if ($entry_point === 'restore') {
                    app(CreditRepository::class)->restore($credit->fresh());
                } else {
                    $this->client->fresh()->service()->getPaidToDate();
                }
                $this->fail('Incomplete or inconsistent cancellation evidence must require manual review.');
            } catch (\LogicException $exception) {
                $this->assertStringContainsString('manual review', $exception->getMessage());
            }
        }

        $this->assertEquals($before, $this->accountingState(), 'Rejected history must leave all accounting unchanged.');
        $this->assertSame($archive_before, json_encode($legacy_payment->fresh()->meta));
    }

    public static function incompleteCancellationHistoryProvider(): iterable
    {
        foreach (['missing archive', 'empty archive', 'missing cancellation', 'missing source application', 'understated cancellation', 'overstated cancellation'] as $variation) {
            foreach ($variation === 'understated cancellation' ? [40, 80] : [40] as $source_amount) {
                foreach ([false, true] as $delete_second_source) {
                    foreach (['read', 'repair', 'scan', 'restore'] as $entry_point) {
                        yield $variation . " / source {$source_amount} / " . ($delete_second_source ? 'both sources deleted' : 'one source live') . " / {$entry_point}" => [
                            $variation, $delete_second_source, $entry_point, $source_amount,
                        ];
                    }
                }
            }
        }
    }

    #[DataProvider('sourcePaymentDeletionProvider')]
    public function testCancellationValidationAllowsRefundsOfUnappliedCash(bool $delete_source): void
    {
        $invoice = $this->createInvoice(100);
        $payment = $this->createPayment(150);
        $this->postJson('/api/v1/payments/refund', [
            'id' => $payment->hashed_id, 'amount' => 20, 'date' => '2026-12-02',
            'gateway_refund' => false, 'email_receipt' => false,
        ])->assertOk();
        $this->putJson('/api/v1/payments/' . $payment->hashed_id, [
            'invoices' => [['invoice_id' => $invoice->hashed_id, 'amount' => 100]],
        ])->assertOk();
        $credit = $this->createLinkedCredit($invoice, 60);
        $this->postJson('/api/v1/credits/bulk?action=delete', ['ids' => [$credit->hashed_id]])->assertOk();
        if ($delete_source) {
            $this->deletePayment($payment);
        }

        foreach (['read', 'repair', 'scan'] as $entry_point) {
            $this->assertReconciliationEntryPoint($entry_point, 0, $delete_source ? 0 : 70, 0);
        }
    }

    #[DataProvider('sourcePaymentDeletionProvider')]
    public function testCancellationValidationAccountsForRefundedCreditApplications(bool $delete_source): void
    {
        $invoice = $this->createInvoice(150);
        $ordinary_credit = $this->createCredit(50);
        $payment = $this->createPayment(100, [[$invoice, 150]], [[$ordinary_credit, 50]]);
        $this->refundInvoicePayment($payment, $invoice, 25);
        $linked_credit = $this->createLinkedCredit($invoice, 100);
        $this->postJson('/api/v1/credits/bulk?action=delete', ['ids' => [$linked_credit->hashed_id]])->assertOk();
        if ($delete_source) {
            $this->deletePayment($payment);
        }

        foreach (['read', 'repair', 'scan'] as $entry_point) {
            $this->assertReconciliationEntryPoint($entry_point, 0, $delete_source ? 0 : 25, $delete_source ? 50 : 25);
        }
    }

    public static function sourcePaymentDeletionProvider(): iterable
    {
        yield 'live source' => [false];
        yield 'deleted source' => [true];
    }

    #[DataProvider('unrelatedUnappliedRefundProvider')]
    public function testDeletedUnappliedRefundHistoryDoesNotHideOrInventCreditCancellations(
        float $refund_amount,
        bool $delete_source,
        string $entry_point,
        string $evidence,
    ): void {
        $unapplied = $this->createPayment(50);
        $this->postJson('/api/v1/payments/refund', [
            'id' => $unapplied->hashed_id, 'amount' => $refund_amount, 'date' => '2026-12-02',
            'gateway_refund' => false, 'email_receipt' => false,
        ])->assertOk();
        $this->deletePayment($unapplied);
        $unapplied = Payment::withTrashed()->findOrFail($unapplied->id);
        $this->assertSame([], $unapplied->meta->deleted_applications);
        if ($evidence !== 'complete') {
            $refund_meta = $unapplied->refund_meta;
            $refund_meta[0]['amount'] = $refund_amount - 1;
            $unapplied->refund_meta = match ($evidence) {
                'missing' => [],
                'malformed' => 'invalid',
                default => $refund_meta,
            };
            $unapplied->saveQuietly();
        }

        $invoice = $this->createInvoice(100);
        $source = $this->createPayment(100, [[$invoice, 100]]);
        $credit = $this->createLinkedCredit($invoice, 100);
        $this->postJson('/api/v1/credits/bulk?action=delete', ['ids' => [$credit->hashed_id]])->assertOk();
        if ($delete_source) {
            $this->deletePayment($source);
        }

        if ($evidence === 'complete') {
            if ($entry_point === 'restore') {
                $this->postJson('/api/v1/credits/bulk?action=restore', ['ids' => [$credit->hashed_id]])->assertOk();
                $this->assertReconciliationEntryPoint('read', 0, $delete_source ? -100 : 0, 100);
            } else {
                $this->assertReconciliationEntryPoint($entry_point, 0, 0, 0);
            }
        } else {
            $this->client->fresh()->forceFill(['paid_to_date' => 17.25])->saveQuietly();
            $before = $this->accountingState();
            if ($entry_point === 'repair') {
                $this->client->fresh()->service()->calculatePaidToDate();
            } elseif ($entry_point === 'scan') {
                $this->assertCount(0, $this->paidToDateCandidates());
            } else {
                try {
                    if ($entry_point === 'restore') {
                        app(CreditRepository::class)->restore($credit->fresh());
                    } else {
                        $this->client->fresh()->service()->getPaidToDate();
                    }
                    $this->fail('Unproven refunds must still require manual review.');
                } catch (\LogicException $exception) {
                    $this->assertStringContainsString('manual review', $exception->getMessage());
                }
            }
            $this->assertEquals($before, $this->accountingState());
        }
        $this->assertSame(json_encode($unapplied->meta), json_encode($unapplied->fresh()->meta));
        $this->assertSame($unapplied->refund_meta, $unapplied->fresh()->refund_meta);
    }

    public static function unrelatedUnappliedRefundProvider(): iterable
    {
        foreach (['read', 'repair', 'scan', 'restore'] as $entry_point) {
            foreach ([10, 50] as $refund_amount) {
                foreach ([false, true] as $delete_source) {
                    yield "complete / refund {$refund_amount} / source deleted " . (int) $delete_source . " / {$entry_point}" => [
                        $refund_amount, $delete_source, $entry_point, 'complete',
                    ];
                }
            }
            foreach (['missing', 'inconsistent', 'malformed'] as $evidence) {
                yield "{$evidence} / {$entry_point}" => [10, false, $entry_point, $evidence];
            }
        }
    }

    #[DataProvider('lawPayCashRefundProvider')]
    public function testLawPayRefundsRetainBothCashPortionsAndReconcile(
        float $refund_amount,
        float $credit_balance,
        float $paid_to_date,
        bool $delete_source,
    ): void {
        $invoice = $this->createInvoice(100);
        $payment = $this->createPayment(150, [[$invoice, 100]]);
        $credit = $this->createLinkedCredit($invoice, 100);
        $job = $this->lawPayRefundJob($payment, $refund_amount, 'balance-refund');
        $job->handle();

        $payment = $payment->fresh();
        $this->assertEquals($refund_amount, $payment->refunded);
        $this->assertEquals(min(100, $refund_amount), $payment->invoices->first()->pivot->refunded);
        $this->assertEquals($credit_balance, $credit->fresh()->balance);
        $this->assertCount($refund_amount > 100 ? 2 : 1, $payment->refund_meta);
        if ($refund_amount > 100) {
            $this->assertEquals($refund_amount - 100, $payment->refund_meta[1]['amount']);
            $this->assertArrayNotHasKey('invoices', $payment->refund_meta[1]);
        }
        $before = $this->accountingState();
        $refund_meta = $payment->refund_meta;
        $job->handle();
        $this->assertEquals($before, $this->accountingState());
        $this->assertSame($refund_meta, $payment->fresh()->refund_meta);

        if ($delete_source) {
            $this->deletePayment($payment);
        }
        foreach (['read', 'repair', 'scan'] as $entry_point) {
            $this->assertReconciliationEntryPoint($entry_point, 0, $delete_source ? -$credit_balance : $paid_to_date, $credit_balance);
        }
    }

    public static function lawPayCashRefundProvider(): iterable
    {
        foreach ([[25, 75, 50], [100, 0, 50], [120, 0, 30], [150, 0, 0]] as $scenario) {
            foreach ([false, true] as $delete_source) {
                yield "refund {$scenario[0]} / source deleted " . (int) $delete_source => [...$scenario, $delete_source];
            }
        }
    }

    public function testLawPaySequentialRefundsShareAllocatedAndUnappliedCash(): void
    {
        $invoice = $this->createInvoice(100);
        $payment = $this->createPayment(200, [[$invoice, 100]]);
        $this->createLinkedCredit($invoice, 100);
        $this->lawPayRefundJob($payment, 120, 'balance-refund-first')->handle();
        $second_job = $this->lawPayRefundJob($payment->fresh(), 30, 'balance-refund-second');
        $second_job->handle();
        $this->assertEquals(150, $payment->fresh()->refunded);
        $this->assertCount(3, $payment->fresh()->refund_meta);
        $this->assertClientTotals(0, 50, 0);
        $before = $this->accountingState();
        $second_job->handle();
        $this->assertEquals($before, $this->accountingState());
        foreach (['read', 'repair', 'scan'] as $entry_point) {
            $this->assertReconciliationEntryPoint($entry_point, 0, 50, 0);
        }
    }

    #[DataProvider('unappliedLawPayRefundProvider')]
    public function testLawPayUnappliedRefundKeepsItsEmptyArchiveReconcilable(float $refund_amount): void
    {
        $payment = $this->createPayment(150);
        $job = $this->lawPayRefundJob($payment, $refund_amount, 'unapplied-balance-refund');
        Event::listen(PaymentWasRefunded::class, function (PaymentWasRefunded $event) {
            app(PaymentRefundedActivity::class)->handle($event);
        });
        $job->handle();
        $this->assertClientTotals(0, 150 - $refund_amount, 0);
        $this->assertEquals($refund_amount, $payment->fresh()->refunded);
        $this->assertCount(1, $payment->fresh()->refund_meta);
        $before = $this->accountingState();
        $job->handle();
        $this->assertEquals($before, $this->accountingState());
        $this->assertSame(1, Activity::query()->where('payment_id', $payment->id)
            ->where('activity_type_id', Activity::REFUNDED_PAYMENT)->count());
        $this->deletePayment($payment);
        $invoice = $this->createInvoice(100);
        $this->createPayment(100, [[$invoice, 100]]);
        $credit = $this->createLinkedCredit($invoice, 100);
        $this->postJson('/api/v1/credits/bulk?action=delete', ['ids' => [$credit->hashed_id]])->assertOk();
        $this->assertReconciliationEntryPoint('read', 0, 0, 0);
        $this->postJson('/api/v1/credits/bulk?action=restore', ['ids' => [$credit->hashed_id]])->assertOk();
        $this->assertReconciliationEntryPoint('read', 0, 0, 100);
    }

    public static function unappliedLawPayRefundProvider(): iterable
    {
        yield 'partial refund' => [20];
        yield 'full refund' => [150];
    }

    #[DataProvider('sourcePaymentDeletionProvider')]
    public function testLegacyLawPayCashTotalsRemainReconcilableWithoutChangingHistory(bool $delete_source): void
    {
        $invoice = $this->createInvoice(100);
        $payment = $this->createPayment(150, [[$invoice, 100]]);
        $this->createLinkedCredit($invoice, 100);
        $this->lawPayRefundJob($payment, 120, 'legacy-balance-refund')->handle();
        $payment = $payment->fresh();
        $payment->refund_meta = array_slice($payment->refund_meta, 0, 1);
        $payment->saveQuietly();
        if ($delete_source) {
            $this->deletePayment($payment);
        }
        $refund_meta = $payment->fresh()->refund_meta;
        foreach (['read', 'repair', 'scan'] as $entry_point) {
            $this->assertReconciliationEntryPoint($entry_point, 0, $delete_source ? 0 : 30, 0);
        }
        $this->assertSame($refund_meta, $payment->fresh()->refund_meta);
    }

    #[DataProvider('sourcePaymentDeletionProvider')]
    public function testUnattributedCashCannotConcealADeletedCreditCancellation(bool $delete_source): void
    {
        $invoice = $this->createInvoice(100);
        $payment = $this->createPayment(150);
        $this->postJson('/api/v1/payments/refund', [
            'id' => $payment->hashed_id, 'amount' => 20, 'date' => '2026-12-02',
            'gateway_refund' => false, 'email_receipt' => false,
        ])->assertOk();
        $this->putJson('/api/v1/payments/' . $payment->hashed_id, [
            'invoices' => [['invoice_id' => $invoice->hashed_id, 'amount' => 100]],
        ])->assertOk();
        $credit = $this->createLinkedCredit($invoice, 60);
        $this->postJson('/api/v1/credits/bulk?action=delete', ['ids' => [$credit->hashed_id]])->assertOk();
        if ($delete_source) {
            $this->deletePayment($payment);
        }
        $payment = $payment->fresh();
        $payment->refund_meta = [];
        $payment->saveQuietly();
        $this->client->fresh()->forceFill(['paid_to_date' => 87.25])->saveQuietly();
        $before = $this->accountingState();
        $this->client->fresh()->service()->calculatePaidToDate();
        $this->assertEquals($before, $this->accountingState());
        $this->assertCount(0, $this->paidToDateCandidates());
        $this->assertSame([], $payment->fresh()->refund_meta);
        $this->expectException(\LogicException::class);
        $this->client->fresh()->service()->getPaidToDate();
    }

    public function testLawPayMixedRefundFailureRollsBackBothCashPortions(): void
    {
        $invoice = $this->createInvoice(100);
        $payment = $this->createPayment(150, [[$invoice, 100]]);
        $this->createLinkedCredit($invoice, 100);
        $job = $this->lawPayRefundJob($payment, 120, 'balance-refund-retry');
        $before = $this->accountingState();
        $fail_write = true;
        DB::listen(function (QueryExecuted $query) use (&$fail_write) {
            if (!$fail_write || !str_starts_with($query->sql, 'update') || !str_contains($query->sql, 'refund_meta')) {
                return;
            }
            foreach ($query->bindings as $binding) {
                $refund_meta = is_string($binding) ? json_decode($binding, true) : null;
                if (is_array($refund_meta) && count($refund_meta) === 2
                    && ($refund_meta[1]['gateway_refund_reference'] ?? null) === 'balance-refund-retry') {
                    throw new \RuntimeException('Injected failure after writing unapplied refund metadata.');
                }
            }
        });
        Event::fake([PaymentWasRefunded::class]);
        try {
            $job->handle();
            $this->fail('The injected write failure must propagate to the queued job.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Injected failure after writing unapplied refund metadata.', $exception->getMessage());
        }
        $this->assertEquals($before, $this->accountingState());
        $this->assertEmpty($payment->fresh()->refund_meta);
        Event::assertNotDispatched(PaymentWasRefunded::class);

        $fail_write = false;
        $job->handle();
        $this->assertEquals(120, $payment->fresh()->refunded);
        $this->assertCount(2, $payment->fresh()->refund_meta);
        $this->assertReconciliationEntryPoint('read', 0, 30, 0);
        Event::assertDispatchedTimes(PaymentWasRefunded::class, 1);
        $after = $this->accountingState();
        $job->handle();
        $this->assertEquals($after, $this->accountingState());
        Event::assertDispatchedTimes(PaymentWasRefunded::class, 1);
    }

    private function lawPayRefundJob(Payment $payment, float $amount, string $refund_reference): LawPayWebhook
    {
        if (!$payment->company_gateway_id) {
            $company_gateway = new CompanyGateway();
            $company_gateway->company_id = $this->company->id;
            $company_gateway->user_id = $this->user->id;
            $company_gateway->gateway_key = 'f4lafbnygsmkflagbqp7zqnfpgeoekdn';
            $company_gateway->config = encrypt(json_encode(['testMode' => true]));
            $company_gateway->fees_and_limits = '';
            $company_gateway->save();
            $payment->company_gateway_id = $company_gateway->id;
        }
        $payment->transaction_reference = 'balance-lawpay-' . $payment->id;
        $payment->saveQuietly();

        return new LawPayWebhook([
            'id' => $payment->transaction_reference, 'status' => 'refunded',
            'event' => 'charge.refund.completed', 'amount' => $amount * 100,
            'refund_id' => $refund_reference,
        ], $this->company->company_key, $payment->company_gateway_id);
    }

    #[DataProvider('cashRedemptionCancellationProvider')]
    public function testCashRedemptionSurvivesCreditDeletionAndRestoration(array $actions, float $paid_to_date, float $credit_balance): void
    {
        $invoice = $this->createInvoice(100);
        $payment = $this->createPayment(100, [[$invoice, 100]]);
        $credit = $this->createLinkedCredit($invoice, 100);
        $this->refundInvoicePayment($payment, $invoice, 25);
        $this->postJson('/api/v1/credits/bulk?action=delete', ['ids' => [$credit->hashed_id]])->assertOk();
        foreach ($actions as $action) {
            if ($action === 'delete_payment') {
                $this->deletePayment($payment);
            } else {
                $this->postJson('/api/v1/credits/bulk?action=' . $action, ['ids' => [$credit->hashed_id]])->assertOk();
            }
        }
        $this->assertEquals(25, $credit->fresh()->paid_to_date);
        $this->assertEquals(75, $credit->fresh()->balance);
        foreach (['read', 'repair', 'scan'] as $entry_point) {
            $this->assertReconciliationEntryPoint($entry_point, 0, $paid_to_date, $credit_balance);
        }
    }

    public static function cashRedemptionCancellationProvider(): iterable
    {
        yield 'restore with live source' => [['restore'], 0, 75];
        yield 'delete source while credit is deleted' => [['delete_payment'], 0, 0];
        yield 'restore after source deletion' => [['delete_payment', 'restore'], -75, 75];
        yield 'delete source after restoration' => [['restore', 'delete_payment'], -75, 75];
    }

    #[DataProvider('archivedCreditProvider')]
    public function testRestoringArchivedCreditDoesNotReinstateItsBalanceTwice(bool $linked): void
    {
        if ($linked) {
            $invoice = $this->createInvoice(100);
            $this->createPayment(100, [[$invoice, 100]]);
            $credit = $this->createLinkedCredit($invoice, 100);
        } else {
            $credit = $this->createCredit(100);
        }
        $before = $this->accountingState();
        $this->postJson('/api/v1/credits/bulk?action=archive', ['ids' => [$credit->hashed_id]])->assertOk();
        $this->assertClientTotals(0, 0, 100);
        $this->postJson('/api/v1/credits/bulk?action=restore', ['ids' => [$credit->hashed_id]])->assertOk();
        $this->assertEquals($before, $this->accountingState());
        $this->assertReconciliationEntryPoint('read', 0, 0, 100);
    }

    public static function archivedCreditProvider(): iterable
    {
        yield 'ordinary credit' => [false];
        yield 'linked credit' => [true];
    }

    public function testLinkedCreditDeletionIsRejectedAfterAllSourceCashHasBeenDeleted(): void
    {
        $invoice = $this->createInvoice(100);
        $payment = $this->createPayment(100, [[$invoice, 100]]);
        $credit = $this->createLinkedCredit($invoice, 100);
        $this->deletePayment($payment);
        $before = $this->accountingState();

        $this->withExceptionHandling()->postJson('/api/v1/credits/bulk?action=delete', ['ids' => [$credit->hashed_id]])->assertUnprocessable();

        $this->assertEquals($before, $this->accountingState());
        $this->assertClientTotals(0, -100, 100);
    }

    public function testArchivedPositiveCreditRefundIsNotLinkedCreditCancellation(): void
    {
        $invoice = $this->createInvoice(150);
        $credit = $this->createCredit(50);
        $payment = $this->createPayment(100, [[$invoice, 150]], [[$credit, 50]]);
        $this->refundInvoicePayment($payment, $invoice, 25);
        $this->postJson('/api/v1/credits/bulk?action=delete', ['ids' => [$credit->hashed_id]])->assertOk();
        $this->deletePayment($payment);

        $this->assertReconciliationEntryPoint('repair', 150, 0, 0);
    }

    public function testArchivedCancellationDoesNotLeakBetweenClients(): void
    {
        $this->createPayment(30);
        $this->createCredit(20);
        $primary_client = $this->client;
        $this->client = Client::factory()->create([
            'company_id' => $this->company->id, 'user_id' => $this->user->id,
            'balance' => 0, 'paid_to_date' => 0, 'credit_balance' => 0,
        ]);
        $invoice = $this->createInvoice(200);
        $payment = $this->createPayment(200, [[$invoice, 200]]);
        $credit = $this->createLinkedCredit($invoice, 200);
        $this->postJson('/api/v1/credits/bulk?action=delete', ['ids' => [$credit->hashed_id]])->assertOk();
        $this->deletePayment($payment);
        $this->client = $primary_client;

        $this->assertReconciliationEntryPoint('repair', 0, 30, 20);
    }

    public function testReconciliationDoesNotReactivateArchivedApplications(): void
    {
        $invoice = $this->createInvoice(100);
        $payment = $this->createPayment(100, [[$invoice, 100]]);
        $credit = $this->createLinkedCredit($invoice, 100);
        $this->postJson('/api/v1/credits/bulk?action=delete', ['ids' => [$credit->hashed_id]])->assertOk();
        $this->deletePayment($payment);
        $deleted_payment = Payment::withTrashed()->findOrFail($payment->id);
        $archive_before = json_encode($deleted_payment->meta);

        $this->client->fresh()->service()->calculatePaidToDate();

        $this->assertSame(0, Paymentable::withTrashed()->where('payment_id', $payment->id)->count());
        $this->assertSame($archive_before, json_encode($deleted_payment->fresh()->meta));
        $this->assertTrue((bool) $deleted_payment->fresh()->is_deleted);
        $this->assertTrue((bool) $credit->fresh()->is_deleted);
    }

    private function createLinkedCredit(Invoice $invoice, float $amount): Credit
    {
        $response = $this->postJson('/api/v1/credits', [
            'client_id' => $this->client->hashed_id,
            'invoice_id' => $invoice->hashed_id,
            'line_items' => [['quantity' => 1, 'cost' => $amount]],
            'is_amount_discount' => true,
        ])->assertOk();

        return Credit::findOrFail($this->decodePrimaryKey($response->json('data.id')));
    }

    private function refundInvoicePayment(Payment $payment, Invoice $invoice, float $amount): void
    {
        $this->postJson('/api/v1/payments/refund', [
            'id' => $payment->hashed_id,
            'amount' => $amount,
            'invoices' => [['invoice_id' => $invoice->hashed_id, 'amount' => $amount]],
            'date' => '2026-12-02',
            'gateway_refund' => false,
            'email_receipt' => false,
        ])->assertOk();
    }

    private function assertReconciliationEntryPoint(string $entry_point, float $balance, float $paid_to_date, float $credit_balance): void
    {
        if ($entry_point === 'repair') {
            $this->client->fresh()->forceFill(['paid_to_date' => $paid_to_date + 17.25])->saveQuietly();
            $before = $this->accountingState();
            $this->client->fresh()->service()->calculatePaidToDate();
            $this->assertClientTotals($balance, $paid_to_date, $credit_balance);
            $after = $this->accountingState();
            foreach (['invoices', 'credits', 'payments', 'applications'] as $entity) {
                $this->assertEquals($before[$entity], $after[$entity], "Recalculation must not rewrite {$entity}.");
            }
            $this->client->fresh()->service()->calculatePaidToDate();
            $this->assertEquals($after, $this->accountingState(), 'Recalculation must be repeatable.');
        } elseif ($entry_point === 'scan') {
            $this->client->fresh()->forceFill(['paid_to_date' => $paid_to_date + 17.25])->saveQuietly();
            $before = $this->accountingState();
            $candidates = $this->paidToDateCandidates();
            $this->assertCount(1, $candidates);
            $this->assertEquals($this->client->id, $candidates->first()->client_id);
            $this->assertEquals($paid_to_date, $candidates->first()->computed_paid_to_date, 'The scanner must propose the independently expected total.');
            $this->assertEquals($before, $this->accountingState(), 'Scanning must not modify accounting.');
            $this->client->fresh()->forceFill(['paid_to_date' => $paid_to_date])->saveQuietly();
            $this->assertCount(0, $this->paidToDateCandidates(), 'A correct total must not be selected for repair.');
        } else {
            $this->assertClientTotals($balance, $paid_to_date, $credit_balance);
            $before = $this->accountingState();
            $this->assertEquals($paid_to_date, $this->client->fresh()->service()->getPaidToDate());
            $this->assertEquals($before, $this->accountingState(), 'Reading the total must not modify accounting.');
        }
    }

    private function paidToDateCandidates(): \Illuminate\Support\Collection
    {
        $command = new CheckData();
        $input = new ArrayInput(['--client_id' => (string) $this->client->id], $command->getDefinition());
        $command->setInput($input);
        $command->setOutput(new OutputStyle($input, new NullOutput()));

        $method = new ReflectionMethod(CheckData::class, 'clientPaidToDateQuery');

        return collect($method->invoke($command));
    }

    private function createInvoice(float $amount): Invoice
    {
        $invoice = InvoiceFactory::create($this->company->id, $this->user->id);
        $invoice->client_id = $this->client->id;
        $invoice->uses_inclusive_taxes = false;
        $item = InvoiceItemFactory::create();
        $item->quantity = 1;
        $item->cost = $amount;
        $invoice->line_items = [$item];
        $invoice->saveQuietly();

        return (new InvoiceSum($invoice))->build()->getInvoice()->service()->markSent()->save();
    }

    private function createCredit(float $amount): Credit
    {
        $credit = CreditFactory::create($this->company->id, $this->user->id);
        $credit->client_id = $this->client->id;
        $credit->uses_inclusive_taxes = false;
        $item = InvoiceItemFactory::create();
        $item->quantity = 1;
        $item->cost = $amount;
        $credit->line_items = [$item];
        $credit->saveQuietly();

        return (new InvoiceSum($credit))->build()->getCredit()->service()->markSent()->save();
    }

    /**
     * @param array<int, array{0: Invoice, 1: int|float}> $invoices
     * @param array<int, array{0: Credit, 1: int|float}> $credits
     */
    private function createPayment(float $amount, array $invoices = [], array $credits = []): Payment
    {
        $response = $this->postJson('/api/v1/payments', [
            'client_id' => $this->client->hashed_id,
            'amount' => $amount,
            'invoices' => array_map(fn ($entry) => ['invoice_id' => $entry[0]->hashed_id, 'amount' => $entry[1]], $invoices),
            'credits' => array_map(fn ($entry) => ['credit_id' => $entry[0]->hashed_id, 'amount' => $entry[1]], $credits),
            'date' => '2026-12-01',
            'email_receipt' => false,
            'idempotency_key' => (string) Str::uuid(),
        ])->assertOk();

        return Payment::findOrFail($this->decodePrimaryKey($response->json('data.id')));
    }

    private function deletePayment(Payment $payment): void
    {
        $this->postJson('/api/v1/payments/bulk?action=delete', ['ids' => [$payment->hashed_id]])->assertOk();
    }

    private function assertClientTotals(float $balance, float $paid_to_date, float $credit_balance): void
    {
        $client = $this->client->fresh();

        $this->assertEquals($balance, $client->balance, 'Client balance must match the remaining receivable.');
        $this->assertEquals($paid_to_date, $client->paid_to_date, 'Client paid_to_date must include the net cash and credit movements.');
        $this->assertEquals($credit_balance, $client->credit_balance, 'Client credit_balance must match the available credit.');
    }

    private function accountingState(): array
    {
        return [
            'client' => $this->client->fresh()->only(['balance', 'paid_to_date', 'credit_balance']),
            'invoices' => Invoice::withTrashed()->where('client_id', $this->client->id)->orderBy('id')->get()
                ->map->only(['id', 'amount', 'balance', 'paid_to_date', 'status_id', 'is_deleted', 'deleted_at'])->all(),
            'credits' => Credit::withTrashed()->where('client_id', $this->client->id)->orderBy('id')->get()
                ->map->only(['id', 'amount', 'balance', 'paid_to_date', 'status_id', 'is_deleted', 'deleted_at'])->all(),
            'payments' => Payment::withTrashed()->where('client_id', $this->client->id)->orderBy('id')->get()
                ->map->only(['id', 'amount', 'applied', 'refunded', 'status_id', 'is_deleted', 'deleted_at'])->all(),
            'applications' => Paymentable::withTrashed()
                ->whereIn('payment_id', Payment::withTrashed()->where('client_id', $this->client->id)->select('id'))
                ->orderBy('id')->get()
                ->map->only(['id', 'payment_id', 'paymentable_id', 'paymentable_type', 'amount', 'refunded', 'deleted_at'])->all(),
        ];
    }
}
