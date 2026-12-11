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

namespace App\Services\Client;

use App\Utils\Ninja;
use App\Utils\Number;
use App\Models\Client;
use App\Models\Credit;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Paymentable;
use App\Services\Credit\CreditCancellationHistory;
use App\Utils\BcMath;
use App\Services\Email\Email;
use App\Utils\Traits\MakesDates;
use Illuminate\Support\Facades\DB;
use App\Services\Email\EmailObject;
use App\Services\Client\MapSettings;
use App\Utils\Traits\GeneratesCounter;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Database\QueryException;
use App\Events\Statement\StatementWasEmailed;
use App\Services\EDocument\Gateway\Storecove\RoutingResolver;
use App\Services\EDocument\Gateway\Storecove\Storecove;

class ClientService
{
    use MakesDates;
    use GeneratesCounter;

    private string $client_start_date;

    private string $client_end_date;

    private bool $completed = true;

    public function __construct(private Client $client) {}

    public function calculateBalance(?Invoice $invoice = null)
    {
        // $pre_client_balance = $this->client->balance;

        try {

            DB::connection(config('database.default'))->transaction(function () {
                $this->client = Client::withTrashed()->where('id', $this->client->id)->lockForUpdate()->firstOrFail();
                $balance = Invoice::withTrashed()
                        ->where('client_id', $this->client->id)
                        ->whereIn('status_id', [Invoice::STATUS_SENT, Invoice::STATUS_PARTIAL])
                        ->where('is_deleted', false)
                        ->sum('balance');

                $this->client->balance = $balance;
                $this->client->saveQuietly();
            }, 2);


        } catch (\Throwable $throwable) {
            nlog("DB ERROR " . $throwable->getMessage());
        }

        return $this;
    }

    public function calculatePaidToDate()
    {
        try {

            DB::connection(config('database.default'))->transaction(function () {
                $this->client = Client::withTrashed()->where('id', $this->client->id)->lockForUpdate()->first();
                $this->client->paid_to_date = $this->getPaidToDate();
                $this->client->saveQuietly();
            }, 2);


        } catch (\Throwable $throwable) {
            nlog("DB ERROR " . $throwable->getMessage());
        }

        return $this;
    }
    /**
     * Seeing too many race conditions under heavy load here.
     *
     * @param  float $amount
     * @return ClientService
     */
    public function updateBalance(float $amount)
    {

        DB::connection(config('database.default'))->transaction(function () use ($amount) {
            $this->client = Client::withTrashed()->where('id', $this->client->id)->lockForUpdate()->first();
            $this->client->balance += $amount;
            $this->client->saveQuietly();
        }, 2);

        return $this;
    }

    public function updateBalanceAndPaidToDate($balance, $paid_to_date)
    {

        DB::connection(config('database.default'))->transaction(function () use ($balance, $paid_to_date) {
            $this->client = Client::withTrashed()->where('id', $this->client->id)->lockForUpdate()->first();
            $this->client->balance += $balance;
            $this->client->paid_to_date += $paid_to_date;
            $this->client->saveQuietly();
        }, 2);

        return $this;
    }

    public function updatePaidToDate($amount)
    {

        DB::connection(config('database.default'))->transaction(function () use ($amount) {
            $this->client = Client::withTrashed()->where('id', $this->client->id)->lockForUpdate()->first();
            $this->client->paid_to_date += $amount;
            $this->client->saveQuietly();
        }, 2);

        return $this;
    }

    public function updatePaymentBalance()
    {

        DB::connection(config('database.default'))->transaction(function () {

            $amount = Payment::query()
                    ->withTrashed()
                    ->where('client_id', $this->client->id)
                    ->where('is_deleted', 0)
                    ->whereIn('status_id', [Payment::STATUS_COMPLETED, Payment::STATUS_PENDING, Payment::STATUS_PARTIALLY_REFUNDED, Payment::STATUS_REFUNDED])
                    ->selectRaw('SUM(payments.amount - payments.applied) as amount')->first()->amount ?? 0;

            $this->client = Client::withTrashed()->where('id', $this->client->id)->lockForUpdate()->first();
            $this->client->payment_balance = $amount;
            $this->client->saveQuietly();
        }, 2);

        return $this;
    }


    public function adjustCreditBalance(mixed $amount)
    {
        DB::connection(config('database.default'))->transaction(function () use ($amount) {
            $this->client = Client::withTrashed()->where('id', $this->client->id)->lockForUpdate()->firstOrFail();
            $this->client->credit_balance = BcMath::add($this->client->credit_balance, $amount);
            $this->client->saveQuietly();
        }, 3);

        return $this;
    }

    /** Cash received (including unapplied cash), plus credit settlements, less linked credit notes. */
    public function getPaidToDate(): float
    {
        $payments = Payment::withTrashed()->where('client_id', $this->client->id)
            ->where('company_id', $this->client->company_id)
            ->where('is_deleted', false)
            ->whereIn('status_id', [Payment::STATUS_PENDING, Payment::STATUS_COMPLETED, Payment::STATUS_PARTIALLY_REFUNDED, Payment::STATUS_REFUNDED]);
        if (Paymentable::withTrashed()->where('paymentable_type', 'invoices')->whereNotNull('deleted_at')
            ->whereIn('payment_id', (clone $payments)->select('id'))->exists()) {
            throw new \LogicException('Paid-to-date reconciliation requires review of deleted invoice applications.');
        }

        $history = new CreditCancellationHistory($this->client);
        $credits = $history->credits();
        $usage = Paymentable::query()->where('paymentable_type', Credit::class)->where('amount', '>', 0)
            ->whereIn('payment_id', (clone $payments)->select('id'))
            ->selectRaw('paymentable_id, COALESCE(SUM(amount - refunded), 0) AS total')
            ->groupBy('paymentable_id')->pluck('total', 'paymentable_id');
        if ($usage->keys()->diff($credits->keys())->isNotEmpty()) {
            throw new \LogicException('Paid-to-date reconciliation requires review of credit ownership.');
        }

        foreach ($credits->where('amount', '>', 0) as $credit) {
            $accounted = BcMath::add($usage->get($credit->id, 0), $history->amount($credit->id, CreditCancellationHistory::REDEMPTION));
            if (!BcMath::equal($accounted, $credit->paid_to_date, $this->client->currency()->precision)) {
                throw new \LogicException('Paid-to-date reconciliation requires review of inconsistent credit applications.');
            }
        }

        $cash = (clone $payments)->selectRaw('COALESCE(SUM(amount - refunded), 0) AS total')->first()->total;
        $credits_used = BcMath::sum($usage->all());
        $linked_credits = $credits->whereNotNull('invoice_id')->where('status_id', '!=', Credit::STATUS_DRAFT);
        $issued = BcMath::sum($linked_credits->pluck('amount')->all());
        $cancelled = '0';
        foreach ($linked_credits as $credit) {
            $cancelled = BcMath::add($cancelled, $history->amount($credit->id, CreditCancellationHistory::REDEMPTION));
            if ($credit->is_deleted) {
                $cancelled = BcMath::add($cancelled, $history->amount($credit->id, CreditCancellationHistory::DELETION));
            }
        }

        return (float) BcMath::sub(BcMath::add($cash, $credits_used), BcMath::sub($issued, $cancelled));
    }


    public function applyNumber(): self
    {
        $x = 1;

        if (isset($this->client->number)) {
            return $this;
        }

        do {
            try {
                $this->client->number = $this->getNextClientNumber($this->client);
                $this->client->saveQuietly();

                $this->completed = false;
            } catch (QueryException $e) {
                $x++;

                if ($x > 50) {
                    $this->completed = false;
                }
            }
        } while ($this->completed);

        return $this;
    }

    public function getCreditBalance(): float
    {
        $credits = Credit::withTrashed()->where('client_id', $this->client->id)
                      ->where('is_deleted', false)
                      ->where(function ($query) {
                          $query->where('due_date', '>=', now()->format('Y-m-d'))
                                  ->orWhereNull('due_date');
                      })
                      ->orderBy('created_at', 'ASC');

        return Number::roundValue($credits->sum('balance'), $this->client->currency()->precision);
    }

    public function getCredits()
    {
        return Credit::query()->where('client_id', $this->client->id)
                  ->where('is_deleted', false)
                  ->where('balance', '>', 0)
                  ->where(function ($query) {
                      $query->where('due_date', '>=', now()->format('Y-m-d'))
                              ->orWhereNull('due_date');
                  })
                  ->orderBy('created_at', 'ASC')->get();
    }

    public function getPaymentMethods(float $amount)
    {
        return (new PaymentMethod($this->client, $amount))->run();
    }

    public function merge(Client $mergable_client)
    {
        $this->client = (new Merge($this->client, $mergable_client))->run();

        return $this;
    }

    /**
     * Generate the client statement.
     *
     * @param array $options
     * @param bool $send_email determines if we should send this statement direct to the client
     */
    public function statement(array $options = [], bool $send_email = false)
    {
        $statement = (new Statement($this->client, $options));

        $pdf = $statement->run();

        if ($send_email && $pdf) {
            // If selected, ignore clients that don't have any invoices to put on the statement.
            if (!empty($options['only_clients_with_invoices']) && $statement->getInvoices()->count() == 0) {
                return false;
            }

            $this->emailStatement($pdf, $statement->options);
            return;
        }

        return $pdf;
    }

    /**
     * Emails the statement to the client
     *
     * @param  mixed $pdf     The pdf blob
     * @param  array  $options The statement options array
     */
    private function emailStatement($pdf, array $options): void
    {
        $this->client_start_date = $this->translateDate($options['start_date'], $this->client->date_format(), $this->client->locale());
        $this->client_end_date = $this->translateDate($options['end_date'], $this->client->date_format(), $this->client->locale());

        $email_object = $this->buildStatementMailableData($pdf);
        Email::dispatch($email_object, $this->client->company);

        event(new StatementWasEmailed($this->client, $this->client->company, $this->client_end_date, Ninja::eventVars()));

    }

    /**
     * Builds and returns an EmailObject for Client Statements
     *
     * @param  mixed $pdf       The PDF to send
     * @return EmailObject      The EmailObject to send
     */
    public function buildStatementMailableData($pdf): EmailObject
    {
        $email = $this->client->present()->email();

        $email_object = new EmailObject();
        $email_object->to = [new Address($email, $this->client->present()->name())];

        $cc_contacts = $this->client
                            ->contacts()
                            ->where('send_email', true)
                            ->where('email', '!=', $email)
                            ->get();

        foreach ($cc_contacts as $contact) {

            $email_object->cc[] = new Address($contact->email, $contact->present()->name());

        }

        $invoice = $this->client->invoices()->whereHas('invitations')->first();

        $invoice = \App\Models\Invoice::where('client_id', $this->client->id)->whereHas('invitations')->first();

        $email_object->attachments = [['file' => base64_encode($pdf), 'name' => ctrans('texts.statement') . ".pdf"]];
        $email_object->client_id = $this->client->id;
        $email_object->entity_class = Invoice::class;
        $email_object->entity_id = $invoice?->id ?? null;
        $email_object->invitation_id = $invoice?->invitations?->first()?->id ?? null;
        $email_object->email_template_subject = 'email_subject_statement';
        $email_object->email_template_body = 'email_template_statement';
        $email_object->variables = [
            '$client' => $this->client->present()->name(),
            '$start_date' => $this->client_start_date,
            '$end_date' => $this->client_end_date,
        ];

        return $email_object;
    }


    public function showSettingsMap(): array
    {
        return (new MapSettings($this->client))->run();
    }

    /**
     * @return array{message: bool}
     */
    public function peppolDiscovery(): array
    {
        if ($this->client->checkDeliveryNetwork()) {
            return ['message' => false];
        }

        $this->client->loadMissing('country', 'company');

        $invoice = Invoice::make([ // @phpstan-ignore-line
            'client_id' => $this->client->id,
            'company_id' => $this->client->company_id,
        ]);
        $invoice->setRelation('client', $this->client);
        $invoice->setRelation('company', $this->client->company);

        $storecove = app(Storecove::class);

        return [
            'message' => (new RoutingResolver($invoice, $storecove->proxy, $storecove->router))
                ->discoverOnPeppol(),
        ];
    }

    /**
     * Saves the client instance
     *
     * @return Client The Client Model
     */
    public function save(): Client
    {
        $this->client->saveQuietly();

        return $this->client->fresh();
    }
}
