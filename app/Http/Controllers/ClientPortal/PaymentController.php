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

namespace App\Http\Controllers\ClientPortal;

use App\Models\Invoice;
use App\Models\Payment;
use App\Utils\HtmlEngine;
use Illuminate\View\View;
use App\Models\GatewayType;
use App\Models\PaymentHash;
use App\Models\PaymentType;
use Illuminate\Http\Request;
use App\Models\CompanyGateway;
use App\Factory\PaymentFactory;
use App\Utils\Traits\MakesHash;
use App\Utils\Traits\MakesDates;
use Illuminate\Routing\Redirector;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Contracts\View\Factory;
use App\PaymentDrivers\Stripe\BankTransfer;
use App\Services\ClientPortal\InstantPayment;
use App\Services\Subscription\SubscriptionService;
use App\Http\Requests\ClientPortal\Payments\PaymentResponseRequest;
use App\Http\Requests\ClientPortal\Payments\ShowPaymentRequest;

/**
 * Class PaymentController.
 */
class PaymentController extends Controller
{
    use MakesHash;
    use MakesDates;

    /**
     * Show the list of payments.
     *
     * @return Factory|View
     */
    public function index()
    {
        return $this->render('payments.index');
    }

    /**
     * Display the specified resource.
     *
     * @param ShowPaymentRequest $request
     * @param Payment $payment
     * @return Factory|View|RedirectResponse|Redirector
     */
    public function show(ShowPaymentRequest $request, Payment $payment)
    {
        return $this->showPayment($payment);
    }

    public function showPayment(Payment $payment)
    {
        $payment->load('invoices');
        $bank_details = false;
        $payment_intent = false;
        $data = false;
        $gateway = false;

        $invoice = $payment->invoices->filter(function ($invoice) {
            return isset($invoice->backup->redirect);
        })->first();

        if ($invoice) {
            $backup = $invoice->backup;
            $url = $backup->redirect;
            $backup->redirect = null;
            $invoice->backup = $backup;
            $invoice->saveQuietly();
            return redirect($url);
        }

        if ($payment->gateway_type_id == GatewayType::DIRECT_DEBIT && $payment->type_id == PaymentType::DIRECT_DEBIT) {
            if (method_exists($payment->company_gateway->driver($payment->client), 'getPaymentIntent')) {
                $stripe = $payment->company_gateway->driver($payment->client);
                $payment_intent = $stripe->getPaymentIntent($payment->transaction_reference);

                $bt = new BankTransfer($stripe);

                match ($payment->currency->code) {
                    'MXN' => $data = $bt->formatDataforMx($payment_intent),
                    'EUR' => $data = $bt->formatDataforEur($payment_intent),
                    'JPY' => $data = $bt->formatDataforJp($payment_intent),
                    'GBP' => $data = $bt->formatDataforUk($payment_intent),
                    default => $data = $bt->formatDataforUk($payment_intent),
                };

                $gateway = $stripe;
            }
        }


        return $this->render('payments.show', [
            'payment' => $payment,
            'bank_details' => $payment_intent ? $data : false,
            'currency' => $payment->currency ? strtolower($payment->currency->code) : strtolower($payment->client->currency()->code),
        ]);
    }

    public function catch_process(Request $request)
    {
        /** If there is a request_hash prop, this is part of a DocuNinja Workflow which we need to handle */
        if ($request->has('request_hash')) {
            $request_hash = $request->input('request_hash');
            $request_array = Cache::get($request_hash);
            $request->merge($request_array);
            return $this->process($request);
        }

        return $this->render('payments.index');
    }

    /**
     * Presents the payment screen for a given
     * gateway and payment method.
     * The request will also contain the amount
     * and invoice ids for reference.
     *
     * @param Request $request
     * @return \Illuminate\Http\RedirectResponse|mixed
     */
    public function process(Request $request)
    {

        if (auth()->guard('contact')->user()->client->requiresDocuNinjaSigning()) {

            $request_hash = \Illuminate\Support\Str::random(64);
            $payable_invoices = array_column($request->input('payable_invoices'), 'invoice_id');
            $ids = $this->transformKeys($payable_invoices);

            $invitations = \App\Models\InvoiceInvitation::with('invoice')
                                                        ->whereIn('invoice_id', $ids)
                                                        ->where('client_contact_id', auth()->guard('contact')->user()->id)
                                                        ->get()
                                                        ->filter(function ($invitation) {
                                                            return !$invitation->invoice->sync?->dn_completed;
                                                        });

            if ($invitations->count() > 0) {

                $invitation = $invitations->first();

                $request->merge(['entity_type' => 'invoice', 'db' => auth()->guard('contact')->user()->company->db, 'request_hash' => $request_hash]);

                Cache::put($request_hash, $request->all(), 60 * 60 * 24);

                return $this->render('components.docuninja', [
                    'invitation_id' => $invitation->id,
                    'entity_type' => 'invoice',
                    'entity_number' => $invitation->invoice->number,
                    'db' => $invitation->company->db,
                    'request_hash' => $request_hash,
                    '_key' => $invitation->key,
                ]);

            }
        }


        return (new InstantPayment($request))->run();
    }

    public function response(PaymentResponseRequest $request)
    {
        /** @var \App\Models\CompanyGateway $gateway **/
        $gateway = $request->getCompanyGateway();
        $payment_hash = PaymentHash::with('fee_invoice')->where('hash', $request->payment_hash)->firstOrFail();

        $invoice = $payment_hash->fee_invoice;

        $client = $invoice ? $invoice->client : auth()->guard('contact')->user()->client;

        // 09-07-2022 catch duplicate responses for invoices that already paid here.
        if ($invoice && $invoice->status_id == Invoice::STATUS_PAID) {

            $invitation = $invoice->invitations->first();

            $variables = ($invitation && auth()->guard('contact')->user()->client->getSetting('show_accept_invoice_terms')) ? (new HtmlEngine($invitation))->generateLabelsAndValues() : false;

            $data = [
                'invoice' => $invoice,
                'key' => false,
                '_key' => false,
                'invitation' => $invitation,
                'variables' => $variables,
                'hash' => false,
                'docuninja_active' => false,
                'requires_signature' => false,
            ];

            if ($request->query('mode') === 'fullscreen') {
                return render('invoices.show-fullscreen', $data);
            }

            return $this->render('invoices.show', $data);
        }

        return $gateway
            ->driver($client)
            ->setPaymentMethod($request->input('gateway_type_id') ?? $request->input('payment_method_id'))
            ->setPaymentHash($payment_hash)
            ->checkRequirements()
            ->processPaymentResponse($request);
    }

    /**
     * Pay for invoice/s using credits only.
     *
     * @param Request $request The request object
     * @return \Illuminate\Http\RedirectResponse        The response view
     */
    public function credit_response(Request $request)
    {
        $key = $request->validate(['payment_hash' => 'required|string|max:255'])['payment_hash'];

        [$hash, $payment, $link, $unpaid] = DB::transaction(function () use ($key) {
            $hash = PaymentHash::where('hash', $key)->lockForUpdate()->firstOrFail();
            abort_if($hash->payment_id !== null, 409);
            abort_if($hash->credits_total() <= 0, 403);

            $contact = auth('contact')->user();
            $items = $hash->data->invoices ?? null;
            abort_unless(is_array($items) && $items, 422);

            $orders = Invoice::whereIn('id', $this->transformKeys(array_column($items, 'invoice_id')))
                ->where('company_id', $contact->company_id)->where('client_id', $contact->client_id)
                ->where('is_deleted', false)->orderBy('id')->lockForUpdate()->get();

            $invoice = $orders->find($hash->fee_invoice_id);
            abort_unless($invoice && $orders->count() === count($items), 404);
            abort_if($orders->contains(fn ($order) => !$order->isPayable()), 409);

            $link = null;
            if (property_exists($hash->data, 'billing_context')) {
                $ctx = $hash->data->billing_context;
                abort_unless($orders->count() === 1 && $invoice->subscription_id
                    && ($ctx->invoice_id ?? null) === $invoice->hashed_id
                    && ($ctx->client_id ?? null) === $this->encodePrimaryKey($contact->client_id)
                    && ($ctx->subscription_id ?? null) === $this->encodePrimaryKey($invoice->subscription_id), 422);
                $link = \App\Models\Subscription::where('company_id', $contact->company_id)
                    ->where('is_deleted', false)->findOrFail($invoice->subscription_id);
            }

            $client = $invoice->client;
            abort_unless(in_array($client->getSetting('use_credits_payment'), ['option', 'always'], true)
                && $client->service()->getCreditBalance() > 0, 403);

            $payment = PaymentFactory::create($invoice->company_id, $invoice->user_id, $client->id);
            $payment->currency_id = $client->getSetting('currency_id');
            $payment->type_id = PaymentType::CREDIT;
            $payment->saveQuietly();
            $hash->payment_id = $payment->id;
            $hash->save();

            $payment = $payment->service()->applyCredits($hash)->save();
            abort_unless($payment->status_id == Payment::STATUS_COMPLETED
                && $payment->invoices()->wherePivotNull('deleted_at')->wherePivot('amount', '>', 0)->exists(), 409);

            foreach ($orders as $order) {
                $order->refresh();
                $order->is_proforma = false;
                $order->saveQuietly();
            }

            return [$hash, $payment, $link, $orders->first(fn ($order) =>
                $order->status_id != Invoice::STATUS_PAID || $order->balance != 0
            )];
        });

        event('eloquent.created: App\Models\Payment', $payment);

        if ($unpaid) {
            return redirect()->route('client.invoice.show', ['invoice' => $unpaid->hashed_id, 'hash' => $request->input('hash')]);
        }

        if ($link) {
            return (new SubscriptionService($link))->completePurchase($hash);
        }

        return redirect()->route('client.payments.show', ['payment' => $this->encodePrimaryKey($payment->id)]);
    }

    public function processCreditPayment(Request $request, array $data)
    {
        return render('gateways.credit.index', $data);
    }
}
