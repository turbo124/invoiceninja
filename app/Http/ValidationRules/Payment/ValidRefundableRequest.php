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

namespace App\Http\ValidationRules\Payment;

use App\Models\Invoice;
use App\Models\Payment;
use App\Services\Credit\CreditCancellationHistory;
use App\Utils\BcMath;
use App\Utils\Traits\MakesHash;
use Illuminate\Contracts\Validation\Rule;

/**
 * Class ValidRefundableRequest.
 */
class ValidRefundableRequest implements Rule
{
    use MakesHash;

    /**
     * @param string $attribute
     * @param mixed $value
     * @return bool
     */
    private $error_msg = '';

    private $input;

    public function __construct($input)
    {
        $this->input = $input;
    }

    public function passes($attribute, $value)
    {
        if (! array_key_exists('id', $this->input)) {
            $this->error_msg = ctrans('texts.payment_id_required');

            return false;
        }

        $payment = Payment::query()->where('id', $this->input['id'])->company()->withTrashed()->first();

        if (! $payment || $payment->is_deleted) {
            $this->error_msg = ctrans('texts.unable_to_retrieve_payment');

            return false;
        }

        $request_invoices = request()->has('invoices') ? $this->input['invoices'] : [];

        if ($payment->invoices()->exists()) {
            $this->checkInvoice($payment->invoices, $request_invoices);
        }

        foreach ($request_invoices as $request_invoice) {
            $this->checkInvoiceIsPaymentable($request_invoice, $payment);
        }

        // Validate total refund doesn't exceed maximum refundable amount
        // Maximum = (payment.amount - payment.refunded) + sum of available credit refunds
        if (! $this->checkTotalRefundableAmount($payment, $request_invoices)) {
            return false;
        }

        if (strlen($this->error_msg) > 1) {
            return false;
        }

        return true;
    }

    private function checkInvoiceIsPaymentable($invoice, $payment)
    {
        $refund_amount = $invoice['amount'];
        /**@var \App\Models\Invoice $invoice **/
        $invoice = Invoice::query()->where('id', $invoice['invoice_id'])->where('company_id', $payment->company_id)->withTrashed()->first();

        if (! $invoice || $invoice->is_deleted) {
            $this->error_msg = 'This invoice is not refundable.';

            return false;
        }

        if ($payment->invoices()->exists()) {
            $paymentable_invoice = $payment->invoices->where('id', $invoice->id)->first();

            if (! $paymentable_invoice) {
                $this->error_msg = ctrans('texts.invoice_not_related_to_payment', ['invoice' => $invoice->number]);

                return false;
            }
        } else {
            $this->error_msg = ctrans('texts.invoice_not_related_to_payment', ['invoice' => $invoice->number]);

            return false;
        }

        if ($invoice->status_id == Invoice::STATUS_REVERSED) {
            try {
                $capacity = (new CreditCancellationHistory($payment->client))->sourceRefundCapacity($invoice);
                if (BcMath::greaterThan($refund_amount, $capacity['available'])) {
                    $this->error_msg = 'Refund would also return value already spent through linked credit.';
                    return false;
                }
            } catch (\LogicException $exception) {
                $this->error_msg = 'Linked credit history requires review before refunding.';
                return false;
            }
        }
    }

    private function checkInvoice($paymentables, $request_invoices)
    {
        if ($request_invoices === []) {
            $this->error_msg = ctrans('texts.refund_without_invoices');
            return false;
        }

        foreach ($request_invoices as $request_invoice) {
            $refundable_amount = $paymentables->filter(fn ($invoice) => $invoice->id == $request_invoice['invoice_id'] && !$invoice->pivot->deleted_at)
                ->sum(fn ($invoice) => max(0, $invoice->pivot->amount - $invoice->pivot->refunded));

            if (BcMath::greaterThan($request_invoice['amount'], $refundable_amount)) {
                $this->error_msg = ctrans('texts.max_refundable_invoice', ['invoice' => $request_invoice['invoice_id'], 'amount' => $refundable_amount]);
                return false;
            }
        }

        return true;
    }

    /**
     * Validate that the total refund amount doesn't exceed maximum refundable.
     * Maximum refundable = (payment.amount - payment.refunded) + sum of available credit refunds
     *
     * This prevents refunding more than what was actually paid (cash + credits).
     *
     * @param Payment $payment
     * @param array $request_invoices
     * @return bool
     */
    private function checkTotalRefundableAmount(Payment $payment, array $request_invoices): bool
    {
        // Calculate total refund amount requested
        $total_refund_requested = '0';

        if (count($request_invoices) > 0) {
            $total_refund_requested = BcMath::sum(collect($request_invoices)->pluck('amount')->all(), 2);
        } elseif (array_key_exists('amount', $this->input)) {
            $total_refund_requested = BcMath::round($this->input['amount'], 2);
        }

        if (BcMath::lessThanOrEqual($total_refund_requested, 0, 2)) {
            return true; // No refund requested
        }

        // Calculate maximum refundable from cash portion
        $max_cash_refund = BcMath::sub($payment->amount, $payment->refunded, 2);

        // Calculate maximum refundable from credits
        $max_credit_refund = '0';
        if ($payment->credits()->exists()) {
            foreach ($payment->credits as $credit) {
                if ($credit->pivot->amount <= 0) {
                    continue;
                }

                $max_credit_refund = BcMath::add($max_credit_refund, BcMath::sub($credit->pivot->amount, $credit->pivot->refunded, 2), 2);
            }
        }

        $max_total_refundable = BcMath::add($max_cash_refund, $max_credit_refund, 2);

        if (BcMath::greaterThan($total_refund_requested, $max_total_refundable, 2)) {
            $this->error_msg = ctrans('texts.max_refundable_payment', [
                'max_refundable' => $max_total_refundable,
            ]);

            return false;
        }

        return true;
    }

    /**
     * @return string
     */
    public function message()
    {
        return $this->error_msg;
    }
}
