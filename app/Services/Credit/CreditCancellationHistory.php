<?php

/**
 * Invoice Ninja (https://invoiceninja.com).
 *
 * @link https://github.com/invoiceninja/invoiceninja source repository
 * @copyright Copyright (c) 2026. Invoice Ninja LLC (https://invoiceninja.com)
 * @license https://www.elastic.co/licensing/elastic-license
 */

namespace App\Services\Credit;

use App\Models\Client;
use App\Models\Credit;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Paymentable;
use App\Utils\BcMath;
use Illuminate\Support\Collection;
use LogicException;

/** Retained credit cancellations and source-refund redemptions for one client. */
class CreditCancellationHistory
{
    public const DELETION = 'credit_delete';
    public const REDEMPTION = 'refund_redemption';

    private ?array $entries = null;
    private Collection $payments;
    private Collection $credits;

    public function __construct(private Client $client) {}

    public static function record(Payment $payment, Paymentable $application, string $reason): void
    {
        if (!$application->id) {
            throw new LogicException('A credit cancellation requires its persisted application identity.');
        }
        $meta = $payment->meta ?? new \stdClass();
        $origins = (object) ($meta->credit_cancellations ?? []);
        $origins->{(string) $application->id} = (object) [
            'credit_id' => $application->paymentable_id,
            'reason' => $reason,
            'reversed' => false,
        ];
        $meta->credit_cancellations = $origins;
        $payment->meta = $meta;
    }

    public static function reverse(Payment $payment, array $entry): void
    {
        $meta = $payment->meta ?? new \stdClass();
        $origins = (object) ($meta->credit_cancellations ?? []);
        $origins->{(string) $entry['id']} = (object) [
            'credit_id' => $entry['credit_id'],
            'reason' => $entry['reason'],
            'reversed' => true,
        ];
        $meta->credit_cancellations = $origins;
        $payment->meta = $meta;
    }

    public function payments(): Collection
    {
        $this->entries();

        return $this->payments;
    }

    public function credits(): Collection
    {
        $this->entries();

        return $this->credits;
    }

    public function entries(): array
    {
        if ($this->entries !== null) {
            return $this->entries;
        }

        $this->payments = Payment::withTrashed()->where('client_id', $this->client->id)
            ->where('company_id', $this->client->company_id)->get()->keyBy('id');
        $this->credits = Credit::withTrashed()->where('client_id', $this->client->id)
            ->where('company_id', $this->client->company_id)->get()->keyBy('id');
        $live_rows = Paymentable::query()->whereIn('payment_id', $this->payments->where('is_deleted', false)->keys())
            ->where('paymentable_type', Credit::class)->where('amount', 0)->get()->groupBy('payment_id');
        $entries = [];
        $seen = [];
        $unknown_refunded_history = false;

        foreach ($this->payments as $payment) {
            $origins = $payment->meta->credit_cancellations ?? [];
            if (!is_array($origins) && !is_object($origins)) {
                throw new LogicException('Invalid credit cancellation metadata requires manual review.');
            }
            $origins = (array) $origins;
            foreach ($origins as $application_id => $origin) {
                if ((!is_array($origin) && !is_object($origin)) || !ctype_digit((string) $application_id) || (int) $application_id <= 0) {
                    throw new LogicException('Invalid credit cancellation identity requires manual review.');
                }
                $origin = (array) $origin;
                if (!isset($origin['credit_id'], $origin['reason']) || !array_key_exists('reversed', $origin)
                    || !is_bool($origin['reversed']) || !in_array($origin['reason'], [self::DELETION, self::REDEMPTION], true)) {
                    throw new LogicException('Invalid credit cancellation state requires manual review.');
                }
            }
            if ($payment->is_deleted) {
                $rows = $payment->meta->deleted_applications ?? null;
                if ($rows === null) {
                    $unknown_refunded_history = $unknown_refunded_history || BcMath::greaterThan($payment->refunded, 0);
                    $rows = [];
                }
                if (!is_array($rows)) {
                    throw new LogicException('Invalid retained payment applications require manual review.');
                }
                if ($rows === [] && BcMath::greaterThan($payment->refunded, 0)) {
                    $unknown_refunded_history = true;
                }
            } else {
                $rows = $live_rows->get($payment->id, collect())->map->getAttributes()->all();
            }

            $matched = [];
            foreach ($rows as $row) {
                $row = is_object($row) ? (array) $row : $row;
                if (!is_array($row) || !isset($row['id'], $row['payment_id'], $row['paymentable_type'], $row['paymentable_id'], $row['amount'], $row['refunded'])
                    || !ctype_digit((string) $row['id']) || (int) $row['id'] <= 0
                    || (int) $row['payment_id'] !== (int) $payment->id || !is_numeric($row['amount']) || !is_numeric($row['refunded'])) {
                    throw new LogicException('Invalid retained payment application identity requires manual review.');
                }
                if ($row['paymentable_type'] !== Credit::class || !BcMath::equal($row['amount'], 0)) {
                    continue;
                }
                if (BcMath::lessThan($row['refunded'], 0)) {
                    throw new LogicException('Negative credit cancellation requires manual review.');
                }
                if (BcMath::equal($row['refunded'], 0)) {
                    continue;
                }
                $credit = $this->credits->get($row['paymentable_id']);
                if (!$credit || !$credit->invoice_id) {
                    throw new LogicException('Credit cancellation ownership requires manual review.');
                }
                $origin = (array) ($origins[$row['id']] ?? []);
                $reason = $origin['reason'] ?? self::DELETION;
                if (!in_array($reason, [self::DELETION, self::REDEMPTION], true)
                    || (isset($origin['credit_id']) && (int) $origin['credit_id'] !== (int) $credit->id)) {
                    throw new LogicException('Credit cancellation origin requires manual review.');
                }
                $entry = [
                    'id' => (int) $row['id'], 'payment_id' => (int) $payment->id,
                    'credit_id' => (int) $credit->id, 'amount' => BcMath::add($row['refunded'], 0),
                    'reason' => $reason, 'reversed' => (bool) ($origin['reversed'] ?? false),
                    'archived' => (bool) $payment->is_deleted,
                ];
                if (isset($seen[$entry['id']]) && $seen[$entry['id']] !== $entry) {
                    throw new LogicException('Conflicting retained credit applications require manual review.');
                }
                $seen[$entry['id']] = $entry;
                $matched[$entry['id']] = true;
                $entries[$entry['id']] = $entry;
            }
            foreach ($origins as $application_id => $origin) {
                $origin = (array) $origin;
                if (!($origin['reversed'] ?? false) && !isset($matched[$application_id])) {
                    throw new LogicException('Missing credit cancellation evidence requires manual review.');
                }
            }
        }

        if ($unknown_refunded_history) {
            foreach ($this->credits as $credit) {
                if ($credit->invoice_id && $credit->is_deleted && BcMath::greaterThan($credit->balance, 0)
                    && !collect($entries)->contains(fn ($entry) => $entry['credit_id'] === (int) $credit->id && !$entry['reversed'])) {
                    throw new LogicException('Missing historical credit cancellation requires manual review.');
                }
            }
        }

        return $this->entries = array_values($entries);
    }

    public function amount(int $credit_id, string $reason): string
    {
        return BcMath::sum(array_column(array_filter($this->entries(), fn ($entry) => $entry['credit_id'] === $credit_id
            && $entry['reason'] === $reason && !$entry['reversed']), 'amount'));
    }

    /** Shared gross refund capacity across all source payments for a reversed invoice. */
    public function sourceRefundCapacity(Invoice $invoice): array
    {
        if ($invoice->client_id != $this->client->id || $invoice->company_id != $this->client->company_id) {
            throw new LogicException('Refund invoice ownership requires manual review.');
        }
        $credits = $this->credits()->where('invoice_id', $invoice->id)->where('status_id', '!=', Credit::STATUS_DRAFT);
        $payment_ids = $this->payments()->where('is_deleted', false)
            ->whereIn('status_id', [Payment::STATUS_PENDING, Payment::STATUS_COMPLETED, Payment::STATUS_PARTIALLY_REFUNDED, Payment::STATUS_REFUNDED])->keys();
        $applications = Paymentable::query()->whereIn('payment_id', $payment_ids)->where('paymentable_type', 'invoices')
            ->where('paymentable_id', $invoice->id)->get();
        $gross = BcMath::sum($applications->map(fn ($entry) => BcMath::sub($entry->amount, $entry->refunded))->all());
        $spent = Paymentable::query()->whereIn('payment_id', $payment_ids)->where('paymentable_type', Credit::class)
            ->whereIn('paymentable_id', $credits->keys())->where('amount', '>', 0)->get()
            ->map(fn ($entry) => BcMath::sub($entry->amount, $entry->refunded))->all();
        $spent = BcMath::sum($spent);
        $cancelled = BcMath::sum(array_column(array_filter($this->entries(), fn ($entry) => !$entry['archived'] && !$entry['reversed']
            && $entry['reason'] === self::DELETION && $credits->has($entry['credit_id'])), 'amount'));
        $gross = BcMath::sub($gross, $cancelled);
        $unused = BcMath::sum($credits->where('is_deleted', false)->pluck('balance')->all());

        return [
            'available' => max(0, BcMath::sub($gross, $spent)),
            'uncredited' => max(0, BcMath::sub(BcMath::sub($gross, $spent), $unused)),
        ];
    }
}
