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
        $linked_invoice_ids = array_fill_keys($this->credits->whereNotNull('invoice_id')->pluck('invoice_id')->all(), true);
        $has_deleted_credit_liability = $this->credits->contains(fn ($credit) => $credit->invoice_id
            && $credit->is_deleted && BcMath::greaterThan($credit->balance, 0));
        $live_rows = Paymentable::query()->whereIn('payment_id', $this->payments->where('is_deleted', false)->keys())
            ->get()->groupBy('payment_id');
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
                $has_archive = $rows !== null;
                if ($rows === null) {
                    $unknown_refunded_history = $unknown_refunded_history || BcMath::greaterThan($payment->refunded, 0);
                    $rows = [];
                }
                if (!is_array($rows)) {
                    throw new LogicException('Invalid retained payment applications require manual review.');
                }
                if ($rows === [] && BcMath::greaterThan($payment->refunded, 0)) {
                    if ($has_archive && $origins === [] && BcMath::equal($payment->applied, 0)) {
                        try {
                            // A complete unapplied-payment archive has no application rows.
                            $this->validateSourceRefundAmounts($payment, [], []);
                        } catch (LogicException) {
                            $unknown_refunded_history = true;
                        }
                    } else {
                        $unknown_refunded_history = true;
                    }
                }
            } else {
                $rows = $live_rows->get($payment->id, collect())->map->getAttributes()->all();
            }

            $matched = [];
            $applications = [];
            $payment_entries = [];
            $is_source_payment = false;
            $requires_cancellation_evidence = $has_deleted_credit_liability;
            foreach ($rows as $row) {
                $row = is_object($row) ? (array) $row : $row;
                if (!is_array($row) || !isset($row['id'], $row['payment_id'], $row['paymentable_type'], $row['paymentable_id'], $row['amount'], $row['refunded'])
                    || !ctype_digit((string) $row['id']) || (int) $row['id'] <= 0
                    || !ctype_digit((string) $row['paymentable_id']) || (int) $row['paymentable_id'] <= 0
                    || (int) $row['payment_id'] !== (int) $payment->id || !is_numeric($row['amount']) || !is_numeric($row['refunded'])
                    || !is_finite((float) $row['amount']) || !is_finite((float) $row['refunded'])) {
                    throw new LogicException('Invalid retained payment application identity requires manual review.');
                }
                $row = [
                    'id' => (int) $row['id'], 'payment_id' => (int) $row['payment_id'],
                    'paymentable_type' => $row['paymentable_type'], 'paymentable_id' => (int) $row['paymentable_id'],
                    'amount' => BcMath::add($row['amount'], 0), 'refunded' => BcMath::add($row['refunded'], 0),
                ];
                if (isset($applications[$row['id']])) {
                    if ($applications[$row['id']] !== $row) {
                        throw new LogicException('Conflicting retained payment applications require manual review.');
                    }
                    continue;
                }
                $applications[$row['id']] = $row;
                if ($row['paymentable_type'] === 'invoices' && isset($linked_invoice_ids[$row['paymentable_id']])) {
                    $is_source_payment = true;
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
                $payment_entries[$entry['id']] = $entry;
                if ($entry['reason'] === self::DELETION && !$entry['reversed']) {
                    $requires_cancellation_evidence = true;
                }
            }
            foreach ($origins as $application_id => $origin) {
                $origin = (array) $origin;
                if (!($origin['reversed'] ?? false) && !isset($matched[$application_id])) {
                    throw new LogicException('Missing credit cancellation evidence requires manual review.');
                }
            }
            if ($is_source_payment || $payment_entries !== []) {
                $this->validateSourceRefundAmounts($payment, $applications, $payment_entries, $requires_cancellation_evidence);
            }
        }

        if ($unknown_refunded_history) {
            foreach ($this->credits as $credit) {
                if ($credit->invoice_id && $credit->is_deleted && BcMath::greaterThan($credit->balance, 0)) {
                    throw new LogicException('Missing historical credit cancellation requires manual review.');
                }
            }
        }

        return $this->entries = array_values($entries);
    }

    private function validateSourceRefundAmounts(Payment $payment, array $applications, array $entries, bool $requires_cancellation_evidence = true): void
    {
        $invoice_amount = '0';
        $invoice_refunded = '0';
        $credit_amount = '0';
        $credit_refunded = '0';
        $invoice_ids = [];
        foreach ($applications as $application) {
            if (!BcMath::greaterThan($application['amount'], 0)) {
                continue;
            }
            if ($application['paymentable_type'] === 'invoices') {
                $invoice_amount = BcMath::add($invoice_amount, $application['amount']);
                $invoice_refunded = BcMath::add($invoice_refunded, $application['refunded']);
                $invoice_ids[$application['paymentable_id']] = true;
            } elseif ($application['paymentable_type'] === Credit::class) {
                $credit_amount = BcMath::add($credit_amount, $application['amount']);
                $credit_refunded = BcMath::add($credit_refunded, $application['refunded']);
            }
        }

        $cancelled = '0';
        foreach ($entries as $entry) {
            if (!isset($invoice_ids[$this->credits->get($entry['credit_id'])->invoice_id])) {
                throw new LogicException('Missing credit cancellation source applications require manual review.');
            }
            // Archived payment refunds remain recorded even after restoring their credit.
            // Cash redemptions are already included in the invoice refund, so do not count them twice.
            if ($entry['reason'] === self::DELETION && ($entry['archived'] || !$entry['reversed'])) {
                $cancelled = BcMath::add($cancelled, $entry['amount']);
            }
        }

        $unapplied_refunded = '0';
        $refund_meta = $payment->refund_meta ?? [];
        if (!is_array($refund_meta)) {
            throw new LogicException('Invalid source payment refund metadata requires manual review.');
        }
        foreach ($refund_meta as $refund) {
            if (!is_array($refund)) {
                throw new LogicException('Invalid source payment refund metadata requires manual review.');
            }
            if (($refund['invoices'] ?? []) !== []) {
                continue;
            }
            if (!isset($refund['amount']) || !is_numeric($refund['amount']) || !is_finite((float) $refund['amount'])
                || BcMath::lessThan($refund['amount'], 0)) {
                throw new LogicException('Invalid unapplied payment refund requires manual review.');
            }
            $unapplied_refunded = BcMath::add($unapplied_refunded, $refund['amount']);
        }

        // An unused cash balance is capacity, not evidence that a refund actually occurred.
        $documented_refund = BcMath::add(BcMath::sub(BcMath::add($invoice_refunded, $unapplied_refunded), $credit_refunded), $cancelled);
        $unapplied_cash = max(0, BcMath::sub($payment->amount, BcMath::sub($invoice_amount, $credit_amount)));
        $unapplied_credit_refunded = max(0, BcMath::sub($credit_refunded, $invoice_refunded));
        $precision = $this->client->currency()->precision;
        $cash_refund_gap = BcMath::sub($payment->refunded, $documented_refund);
        $known_unapplied_cash_refunded = max(0, BcMath::sub($unapplied_refunded, $unapplied_credit_refunded));
        // Older gateway writers omitted remainder metadata. The recorded cash is still
        // authoritative when no cancellation liability depends on that missing detail.
        $is_legacy_cash_refund = !$requires_cancellation_evidence
            && BcMath::greaterThan($cash_refund_gap, 0, $precision)
            && BcMath::equal($payment->applied, BcMath::sub($invoice_amount, $credit_amount), $precision)
            && BcMath::lessThanOrEqual(BcMath::add($known_unapplied_cash_refunded, $cash_refund_gap), $unapplied_cash, $precision);
        if (BcMath::lessThan($documented_refund, 0, $precision)
            || (!BcMath::equal($documented_refund, $payment->refunded, $precision) && !$is_legacy_cash_refund)
            || BcMath::greaterThan($known_unapplied_cash_refunded, $unapplied_cash, $precision)) {
            throw new LogicException('Inconsistent source payment refunds require manual review.');
        }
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
