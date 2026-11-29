<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\CompanyUser;
use App\Models\Location;
use App\Models\User;
use App\Models\Vendor;
use App\Services\Pdf\JsonDesignService;
use App\Services\Pdf\PdfService;
use App\Utils\VendorHtmlEngine;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Session;
use Tests\MockAccountData;
use Tests\TestCase;

class VendorLocationTest extends TestCase
{
    use DatabaseTransactions;
    use MockAccountData;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeTestData();
        Session::start();

        $this->withHeaders([
            'X-API-TOKEN' => $this->token,
            'X-API-SECRET' => config('ninja.api_secret'),
        ]);
    }

    public function testVendorLocationCrud(): void
    {
        $response = $this->postJson('/api/v1/locations', [
            'vendor_id' => $this->vendor->hashed_id,
            'name' => 'Warehouse',
            'address1' => '10 Warehouse Road',
            'country_id' => null,
            'is_shipping_location' => true,
            'custom_value1' => 'Dock 2',
        ])->assertOk();

        $location_id = $response->json('data.id');
        $location = Location::findOrFail($this->decodePrimaryKey($location_id));

        $this->getJson('/api/v1/locations/' . $location_id)
            ->assertOk()
            ->assertJsonPath('data.vendor_id', $this->vendor->hashed_id)
            ->assertJsonPath('data.custom_value1', 'Dock 2');

        $this->putJson('/api/v1/locations/' . $location_id, [
            'address1' => '20 Warehouse Road',
        ])->assertOk()->assertJsonPath('data.address1', '20 Warehouse Road');

        $this->getJson('/api/v1/locations?vendor_id=' . $this->vendor->hashed_id)
            ->assertOk()->assertJsonFragment(['id' => $location_id]);

        $this->getJson('/api/v1/locations?vendor_id=' . $this->encodePrimaryKey($this->vendor->id + 1000000))
            ->assertOk()->assertJsonMissing(['id' => $location_id]);

        $this->getJson('/api/v1/vendors/' . $this->vendor->hashed_id . '?include=locations')
            ->assertOk()->assertJsonFragment(['id' => $location_id]);

        foreach ([
            ['archive', true, false],
            ['restore', false, false],
            ['delete', true, true],
            ['restore', false, false],
        ] as [$action, $is_archived, $is_deleted]) {
            $this->postJson('/api/v1/locations/bulk', [
                'action' => $action,
                'ids' => [$location_id],
            ])->assertOk();

            $location->refresh();

            $this->assertSame($is_archived, $location->trashed());
            $this->assertSame($is_deleted, $location->is_deleted);
        }

        $this->deleteJson('/api/v1/locations/' . $location_id)
            ->assertOk()->assertJsonPath('data.is_deleted', true);
    }

    public function testLocationNamesAreScopedToTheirOwner(): void
    {
        $other_vendor = Vendor::factory()->create([
            'company_id' => $this->company->id,
            'user_id' => $this->user->id,
        ]);

        foreach ([
            ['vendor_id' => $this->vendor->hashed_id],
            ['vendor_id' => $other_vendor->hashed_id],
            ['client_id' => $this->client->hashed_id],
        ] as $owner) {
            $this->postJson('/api/v1/locations', [
                ...$owner,
                'name' => 'Head Office',
            ])->assertOk();
        }

        $this->postJson('/api/v1/locations', [
            'vendor_id' => $this->vendor->hashed_id,
            'name' => 'Head Office',
        ])->assertUnprocessable()->assertJsonValidationErrors('name');

        $location = $this->createVendorLocation(['name' => 'Warehouse']);

        $this->putJson('/api/v1/locations/' . $location->hashed_id, [
            'name' => 'Head Office',
        ])->assertUnprocessable()->assertJsonValidationErrors('name');

        $this->putJson('/api/v1/locations/' . $location->hashed_id, [
            'name' => 'Warehouse',
        ])->assertOk();
    }

    public function testLocationOwnersCannotBeChangedOrCleared(): void
    {
        foreach ([
            ['vendor_id' => $this->vendor->id, 'client_id' => null],
            ['vendor_id' => null, 'client_id' => $this->client->id],
        ] as $owner) {
            $location = $this->createVendorLocation($owner);

            $this->putJson('/api/v1/locations/' . $location->hashed_id, [
                'vendor_id' => $owner['vendor_id'] ? null : $this->vendor->hashed_id,
                'client_id' => $owner['client_id'] ? null : $this->client->hashed_id,
                'address1' => 'Updated address',
            ])->assertOk();

            $location->refresh();

            $this->assertEquals($owner['vendor_id'], $location->vendor_id);
            $this->assertEquals($owner['client_id'], $location->client_id);
            $this->assertSame('Updated address', $location->address1);
        }
    }

    public function testLocationCreationRequiresOneOwnerFromTheCompany(): void
    {
        $this->postJson('/api/v1/locations', ['name' => 'Unowned'])
            ->assertUnprocessable();

        $this->postJson('/api/v1/locations', [
            'name' => 'Two owners',
            'vendor_id' => $this->vendor->hashed_id,
            'client_id' => $this->client->hashed_id,
        ])->assertUnprocessable();

        $other_company = Company::factory()->create(['account_id' => $this->account->id]);
        $other_vendor = Vendor::factory()->create([
            'company_id' => $other_company->id,
            'user_id' => $this->user->id,
        ]);

        $this->postJson('/api/v1/locations', [
            'name' => 'Other company',
            'vendor_id' => $other_vendor->hashed_id,
        ])->assertUnprocessable()->assertJsonValidationErrors('vendor_id');

        $location = $this->createVendorLocation([
            'company_id' => $other_company->id,
            'vendor_id' => $other_vendor->id,
        ]);

        $this->getJson('/api/v1/locations/' . $location->hashed_id)->assertUnauthorized();
        $this->putJson('/api/v1/locations/' . $location->hashed_id, [
            'address1' => 'Other company address',
        ])->assertUnauthorized();
        $this->deleteJson('/api/v1/locations/' . $location->hashed_id)->assertUnauthorized();
    }

    public function testVendorPermissionsApplyToLocationsCreatedByAnotherUser(): void
    {
        $other_user = User::factory()->create([
            'account_id' => $this->account->id,
            'email' => uniqid('vendor-location-') . '@example.test',
        ]);
        $this->vendor->user_id = $other_user->id;
        $this->vendor->save();
        $location = $this->createVendorLocation(['user_id' => $other_user->id]);

        CompanyUser::query()->where('company_id', $this->company->id)->where('user_id', $this->user->id)->update([
            'is_owner' => false,
            'is_admin' => false,
            'permissions' => '["edit_vendor"]',
        ]);

        $this->getJson('/api/v1/locations/' . $location->hashed_id)->assertOk();
        $this->putJson('/api/v1/locations/' . $location->hashed_id, [
            'address1' => 'Edited by vendor manager',
        ])->assertOk();

        CompanyUser::query()->where('company_id', $this->company->id)->where('user_id', $this->user->id)->update([
            'permissions' => '["view_vendor"]',
        ]);

        $this->getJson('/api/v1/locations/' . $location->hashed_id)->assertOk();
        $this->putJson('/api/v1/locations/' . $location->hashed_id, [
            'address1' => 'Not permitted',
        ])->assertUnauthorized();
    }

    public function testPurchaseOrderLocationValidationMatchesAcrossRequests(): void
    {
        $other_vendor = Vendor::factory()->create([
            'company_id' => $this->company->id,
            'user_id' => $this->user->id,
        ]);
        $other_company = Company::factory()->create(['account_id' => $this->account->id]);

        foreach ([
            ['vendor_id' => $other_vendor->id],
            ['vendor_id' => null, 'client_id' => $this->client->id],
            ['company_id' => $other_company->id],
        ] as $attributes) {
            $location = $this->createVendorLocation($attributes);
            $payload = [
                'vendor_id' => $this->vendor->hashed_id,
                'location_id' => $location->hashed_id,
            ];

            $this->postJson('/api/v1/purchase_orders', $payload)
                ->assertUnprocessable()->assertJsonValidationErrors('location_id');

            $this->putJson('/api/v1/purchase_orders/' . $this->purchase_order->hashed_id, $payload)
                ->assertUnprocessable()->assertJsonValidationErrors('location_id');

            $this->postJson('/api/v1/live_preview/purchase_order', $payload)
                ->assertUnprocessable()->assertJsonValidationErrors('location_id');
        }
    }

    public function testPurchaseOrderCanSelectRetainAndClearHistoricalLocations(): void
    {
        $location = $this->createVendorLocation();
        $location->delete();

        $response = $this->postJson('/api/v1/purchase_orders', [
            'vendor_id' => $this->vendor->hashed_id,
            'location_id' => $location->hashed_id,
        ])->assertOk();

        $purchase_order_id = $response->json('data.id');

        $this->getJson('/api/v1/purchase_orders/' . $purchase_order_id . '?include=location')
            ->assertOk()->assertJsonFragment(['name' => $location->name]);

        $this->putJson('/api/v1/purchase_orders/' . $purchase_order_id, [
            'private_notes' => 'Keep the location',
        ])->assertOk()->assertJsonPath('data.location_id', $location->hashed_id);

        $this->putJson('/api/v1/purchase_orders/' . $purchase_order_id, [
            'location_id' => null,
        ])->assertOk();

        $this->getJson('/api/v1/purchase_orders/' . $purchase_order_id)
            ->assertOk()->assertJsonPath('data.location_id', '');
    }

    public function testPurchaseOrderAddressResolutionAndClientShippingPrecedence(): void
    {
        $this->vendor->update(['address1' => 'Vendor Main Address']);
        $this->client->update(['address1' => 'Client Business Address']);
        $settings = clone $this->company->settings;
        $settings->company_logo = '';
        $settings->show_shipping_address = true;

        foreach ([null, false, true] as $is_shipping_location) {
            $location = $is_shipping_location === null ? null : $this->createVendorLocation([
                'name' => 'Selected Location',
                'address1' => 'Selected Address',
                'country_id' => null,
                'is_shipping_location' => $is_shipping_location,
            ]);

            foreach ([null, '', 'Client Shipping Address'] as $client_shipping_address) {
                $this->client->update(['shipping_address1' => $client_shipping_address ?? '']);
                $this->purchase_order->client_id = $client_shipping_address === null ? null : $this->client->id;
                $this->purchase_order->location_id = $location?->id;
                $this->purchase_order->setRelation('client', $client_shipping_address === null ? null : $this->client);
                $this->purchase_order->setRelation('location', $location);

                $invitation = $this->purchase_order->invitations()->firstOrFail();
                $invitation->setRelation('purchase_order', $this->purchase_order);

                $data = (new VendorHtmlEngine($invitation))->setSettings($settings)->makeValues();
                $business_address = $is_shipping_location === false ? 'Selected Address' : 'Vendor Main Address';
                $shipping_address = $client_shipping_address ?: ($location ? 'Selected Address' : $business_address);
                $shipping_recipient = $client_shipping_address
                    ? $this->client->present()->name()
                    : $this->vendor->present()->name();

                $this->assertSame($business_address, $data['$vendor.address1']);
                $this->assertStringContainsString($business_address, $data['$vendor.address']);
                $this->assertSame($shipping_address, $data['$client.shipping_address1']);
                $this->assertStringContainsString($shipping_address, $data['$client.shipping_address']);
                $this->assertSame($shipping_recipient, $data['$shipping.recipient']);
                $this->assertSame('flex', $data['$show_shipping_address']);

                if ($client_shipping_address !== null) {
                    $this->assertSame('Client Business Address', $data['$client.address1']);
                }
            }
        }

        $settings->show_shipping_address = false;
        $data = (new VendorHtmlEngine($invitation))->setSettings($settings)->makeValues();
        $this->assertSame('none', $data['$show_shipping_address']);
    }

    public function testPurchaseOrderLivePreviewAcceptsVendorLocationsWithoutAClient(): void
    {
        $settings = $this->company->settings;
        $settings->company_logo = '';
        $settings->show_shipping_address = true;
        $this->company->settings = $settings;
        $this->company->save();

        $location = $this->createVendorLocation(['is_shipping_location' => true]);
        $location->delete();

        $this->postJson('/api/v1/live_preview/purchase_order', [
            'vendor_id' => $this->vendor->hashed_id,
            'location_id' => $location->hashed_id,
        ])->assertOk()->assertHeader('Content-Type', 'application/pdf');
    }

    public function testCountryDefaultsApplyToClientAndVendorLocationStoreAndUpdate(): void
    {
        $settings = $this->company->settings;
        $settings->country_id = '840';
        $this->company->settings = $settings;
        $this->company->save();

        foreach ([
            ['vendor_id' => $this->vendor->hashed_id],
            ['client_id' => $this->client->hashed_id],
        ] as $owner) {
            foreach ([[], ['country_id' => null], ['country_id' => 4]] as $case_id => $country_input) {
                $expected_country_id = (string) ($country_input['country_id'] ?? 840);

                $response = $this->postJson('/api/v1/locations', [
                    ...$owner,
                    ...$country_input,
                    'name' => 'Country default ' . $case_id,
                ])->assertOk()->assertJsonPath('data.country_id', $expected_country_id);

                $location = Location::findOrFail($this->decodePrimaryKey($response->json('data.id')));
                $location->country_id = 4;
                $location->save();

                $this->putJson('/api/v1/locations/' . $location->hashed_id, [
                    ...$country_input,
                    'address1' => 'Updated address',
                ])->assertOk()->assertJsonPath('data.country_id', $expected_country_id);

                if (isset($owner['client_id'])) {
                    $this->invoice->location_id = $location->id;
                    $this->invoice->unsetRelation('location');
                    $data = $this->invoice->service()->location();

                    $this->assertNotEmpty($data['country_name']);
                    $this->assertEquals($expected_country_id, $data['country']->id);
                }
            }
        }
    }

    public function testInvalidCompanyCountryDefaultsAreRejectedOnStoreAndUpdate(): void
    {
        $location = $this->createVendorLocation();

        foreach ([[], ['country_id' => null], ['country_id' => ''], ['country_id' => 999999]] as $country_input) {
            $settings = $this->company->settings;

            if (array_key_exists('country_id', $country_input)) {
                $settings->country_id = $country_input['country_id'];
            } else {
                unset($settings->country_id);
            }

            $this->company->settings = $settings;
            $this->company->save();

            $this->postJson('/api/v1/locations', [
                'vendor_id' => $this->vendor->hashed_id,
                'name' => 'Invalid default',
            ])->assertUnprocessable()->assertJsonValidationErrors('country_id');

            $this->putJson('/api/v1/locations/' . $location->hashed_id, [
                'address1' => 'Invalid default',
            ])->assertUnprocessable()->assertJsonValidationErrors('country_id');
        }
    }

    public function testJsonShippingBlocksRenderTheResolvedRecipientAndAddress(): void
    {
        $settings = $this->company->settings;
        $settings->company_logo = '';
        $this->company->settings = $settings;
        $this->company->save();
        $this->vendor->update(['name' => 'Vendor Recipient']);
        $this->client->update(['name' => 'Linked Client']);
        $location = $this->createVendorLocation([
            'is_shipping_location' => true,
            'address1' => 'Vendor Shipping Address',
        ]);

        foreach ([
            [true, '', 'Vendor Recipient', 'Vendor Shipping Address'],
            [true, 'Client Shipping Address', 'Linked Client', 'Client Shipping Address'],
            [false, '', 'Vendor Recipient', 'Vendor Shipping Address'],
        ] as [$has_client, $client_shipping_address, $expected_recipient, $expected_address]) {
            $this->client->update(['shipping_address1' => $client_shipping_address]);
            $this->purchase_order->client_id = $has_client ? $this->client->id : null;
            $this->purchase_order->location_id = $location->id;
            $this->purchase_order->save();

            foreach ([
                ['fieldConfigs' => [
                    ['variable' => '$client.name'],
                    ['variable' => '$client.shipping_address1'],
                ]],
                ['content' => '$client.name' . "\n" . '$client.shipping_address1'],
            ] as $properties) {
                $invitation = $this->purchase_order->invitations()->firstOrFail();
                $design = [
                    'pageSettings' => [],
                    'blocks' => [[
                        'id' => 'shipping',
                        'type' => 'client-shipping-info',
                        'gridPosition' => ['x' => 0, 'y' => 0, 'w' => 12, 'h' => 3],
                        'properties' => $properties,
                    ]],
                ];

                $service = (new PdfService($invitation, PdfService::PURCHASE_ORDER))->bootForPreviewDesign($design);
                $html = (new JsonDesignService($service, $design))->build();

                $this->assertSame('json_design', $service->document_type);
                $this->assertStringContainsString($expected_address, $html);
                $this->assertStringContainsString($expected_recipient, $html);
                $this->assertStringNotContainsString(
                    $expected_recipient === 'Linked Client' ? 'Vendor Recipient' : 'Linked Client',
                    $html
                );
            }
        }
    }

    public function testTraditionalPurchaseOrderRendersTheBusinessLocationName(): void
    {
        $settings = $this->company->settings;
        $settings->company_logo = '';
        $settings->pdf_variables->vendor_details = [
            '$vendor.name',
            '$vendor.number',
            '$vendor.vat_number',
            '$vendor.address1',
            '$vendor.address2',
            '$vendor.city_state_postal',
            '$vendor.country',
            '$vendor.phone',
            '$contact.email',
        ];
        $this->company->settings = $settings;
        $this->company->save();

        $location = $this->createVendorLocation([
            'name' => 'Selected Business Location',
            'is_shipping_location' => false,
        ]);
        $this->purchase_order->location_id = $location->id;
        $this->purchase_order->save();

        $invitation = $this->purchase_order->invitations()->firstOrFail();
        $service = (new PdfService($invitation, PdfService::PURCHASE_ORDER))->boot();

        $document = new \DOMDocument();
        @$document->loadHTML($service->getHtml());
        $location_nodes = (new \DOMXPath($document))->query('//*[@data-ref="vendor_details-vendor.location_name"]');

        $this->assertSame(1, $location_nodes->length);
        $this->assertSame('Selected Business Location', trim($location_nodes->item(0)->textContent));
    }

    private function createVendorLocation(array $attributes = []): Location
    {
        return Location::factory()->create([
            'company_id' => $this->company->id,
            'user_id' => $this->user->id,
            'vendor_id' => $this->vendor->id,
            'client_id' => null,
            'custom_value1' => 'Dock 2',
            ...$attributes,
        ]);
    }
}
