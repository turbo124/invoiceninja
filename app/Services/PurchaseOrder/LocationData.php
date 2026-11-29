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

namespace App\Services\PurchaseOrder;

use App\Models\Client;
use App\Models\Location;
use App\Models\PurchaseOrder;
use App\Models\Vendor;
use App\Services\AbstractService;

class LocationData extends AbstractService
{
    public function __construct(private PurchaseOrder $purchase_order) {}

    public function run(bool $set_countries = true): array
    {
        $location = $this->purchase_order->location;
        $business_location = $location && !$location->is_shipping_location ? $location : null;
        $shipping_location = $location && $location->is_shipping_location ? $location : null;

        $business_address = $this->resolveAddress($business_location ?? $this->purchase_order->vendor);
        $client = $this->purchase_order->client;

        if (filled($client?->shipping_address1)) {
            $shipping_address = $this->resolveAddress($client, 'shipping_');
            $shipping_location_name = '';
            $shipping_recipient = $client->present()->name();
        } elseif ($shipping_location) {
            $shipping_address = $this->resolveAddress($shipping_location);
            $shipping_location_name = $shipping_location->name ?? '';
            $shipping_recipient = $this->purchase_order->vendor->present()->name();
        } else {
            $shipping_address = $business_address;
            $shipping_location_name = $business_location?->name ?? '';
            $shipping_recipient = $this->purchase_order->vendor->present()->name();
        }

        $data = [
            'location_name' => $business_location?->name ?? '',
            ...$business_address,
            'shipping_location_name' => $shipping_location_name,
            'shipping_recipient' => $shipping_recipient,
            'shipping_exists' => strlen($shipping_address['address1']) > 0,
        ];

        foreach ($shipping_address as $key => $value) {
            $data['shipping_' . $key] = $value;
        }

        if (!$set_countries) {
            unset($data['country'], $data['shipping_country']);
        }

        return $data;
    }

    private function resolveAddress(Location|Vendor|Client $source, string $prefix = ''): array
    {
        $data = [];

        foreach (['address1', 'address2', 'city', 'state', 'postal_code'] as $field) {
            $data[$field] = (string) ($source->{$prefix . $field} ?? '');
        }

        $country = $source->{$prefix . 'country'} ?? $this->purchase_order->company->country();

        $data['country'] = $country;
        $data['country_name'] = $country?->name ?? '';
        $data['country_code'] = $country?->iso_3166_2 ?? '';

        $city_state_postal = trim($this->purchase_order->vendor->present()->cityStateZip(
            $data['city'],
            $data['state'],
            $data['postal_code'],
            (bool) ($country?->swap_postal_code ?? false)
        ));

        $address_lines = array_filter(
            [$data['address1'], $data['address2'], $city_state_postal, $data['country_name']],
            static fn (string $line): bool => $line !== ''
        );

        $data['address'] = implode('<br/>', array_map(
            static fn (string $line): string => e($line),
            $address_lines
        ));

        return $data;
    }
}
