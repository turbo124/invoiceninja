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

namespace App\Repositories;

use App\Models\Credit;
use App\Models\Client;
use App\Services\Credit\CreditCancellationHistory;
use Illuminate\Support\Facades\DB;
use App\Models\CreditInvitation;
use App\Utils\Traits\MakesHash;

/**
 * CreditRepository.
 */
class CreditRepository extends BaseRepository
{
    use MakesHash;

    public function __construct() {}

    /**
     * Saves the client and its contacts.
     *
     * @param array $data The data
     * @param Credit $credit
     * @return     Credit|Credit|null  Credit Object
     * @throws \ReflectionException
     */
    public function save(array $data, Credit $credit): ?Credit
    {
        return $this->alternativeSave($data, $credit);
    }

    public function getInvitationByKey($key): ?CreditInvitation
    {
        return CreditInvitation::query()->where('key', $key)->first();
    }

    public function delete($credit)
    {
        return DB::connection(config('database.default'))->transaction(function () use ($credit) {
            Client::withTrashed()->where('id', $credit->client_id)->lockForUpdate()->firstOrFail();
            $credit = Credit::withTrashed()->where('id', $credit->id)->lockForUpdate()->firstOrFail();
            if ($credit->is_deleted) {
                return $credit;
            }

            $credit = $credit->service()->deleteCredit()->save();

            parent::delete($credit);

            return $credit;
        }, 3);
    }

    public function restore($credit)
    {
        return DB::connection(config('database.default'))->transaction(function () use ($credit) {
            Client::withTrashed()->where('id', $credit->client_id)->lockForUpdate()->firstOrFail();
            $credit = Credit::withTrashed()->where('id', $credit->id)->lockForUpdate()->firstOrFail();
            if (!$credit->trashed()) {
                return $credit;
            }

            $was_deleted = (bool) $credit->is_deleted;
            if ($was_deleted && $credit->invoice_id) {
                (new CreditCancellationHistory($credit->client))->entries();
            }
            parent::restore($credit);
            if ($was_deleted) {
                $credit = $credit->service()->restoreCredit()->save();
            }

            return $credit;
        }, 3);
    }
}
