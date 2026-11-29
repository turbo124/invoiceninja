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

namespace App\Policies;

use App\Models\User;

/**
 * Class ClientPolicy.
 */
class LocationPolicy extends EntityPolicy
{
    /**
     *  Checks if the user has create permissions.
     *
     * @param  User $user
     * @return bool
     */
    public function create(User $user): bool
    {
        return $user->isAdmin() || 
        $user->hasPermission('create_vendor') || 
        $user->hasPermission('create_client') || 
        $user->hasPermission('create_all');
    }

    public function view(User $user, $entity): bool
    {
        if ($entity->company_id != $user->companyId()) {
            return false;
        }

        $owner = $entity->vendor ?? $entity->client;

        return parent::view($user, $entity)
            || ($owner && $user->can('view', $owner));
    }

    public function edit(User $user, $entity): bool
    {
        if ($entity->company_id != $user->companyId()) {
            return false;
        }

        $owner = $entity->vendor ?? $entity->client;

        return parent::edit($user, $entity)
            || ($owner && $user->can('edit', $owner));
    }
}
