<?php

/**
 * Credit Ninja (https://creditninja.com).
 *
 * @link https://github.com/creditninja/creditninja source repository
 *
 * @copyright Copyright (c) 2022. Credit Ninja LLC (https://creditninja.com)
 *
 * @license https://www.elastic.co/licensing/elastic-license
 */

namespace App\Http\ValidationRules\Credit;

use App\Models\Invoice;
use App\Utils\BcMath;
use Illuminate\Contracts\Validation\Rule;

/**
 * Class ValidInvoiceCreditRule.
 */
class ValidInvoiceCreditRule implements Rule
{
    public $error_message;

    public function __construct() {}

    /**
     * @param string $attribute
     * @param mixed $value
     * @return bool
     */
    public function passes($attribute, $value)
    {
        return $this->checkIfCreditInvoiceValid($value); //if it exists, return false!
    }

    /**
     * @return string
     */
    public function message()
    {
        return $this->error_message;
    }

    /**
     * @return bool
     */
    private function checkIfCreditInvoiceValid($value): bool
    {
        
    $invoice = Invoice::withTrashed()
            ->company()
            ->where('id',$value)
            ->where('is_deleted', false)
            ->whereIn('status_id', [
                Invoice::STATUS_PARTIAL,
                Invoice::STATUS_PAID,
            ])
            ->first();

        if (!$invoice) {
            $this->error_message = ctrans(
                'texts.invoice_cannot_be_reversed'
            );

            return false;
        }

        if (!BcMath::greaterThan($invoice->paid_to_date, 0)) {
            $this->error_message = ctrans(
                'texts.invoice_cannot_be_reversed'
            );

            return false;
        }

        $existing_credit_amounts = $invoice->credits()->sum('amount');

        if ($this->sumCredit() > ($invoice->amount - $invoice->balance - $existing_credit_amounts)) {
            $this->error_message = 'Credit cannot exceed the payment / credits already applied to invoice.';

            return false;
        }

        return true;
    }

    private function sumCredit()
    {
        $cost = 0;

        foreach (request()->input('line_items') as $item) {
            $item = (array) $item;
            $cost += $item['cost'] * $item['quantity'];
        }

        return $cost;
    }
}
