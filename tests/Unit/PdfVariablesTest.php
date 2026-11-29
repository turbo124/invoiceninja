<?php

/**
 * Invoice Ninja (https://invoiceninja.com).
 *
 * @link https://github.com/invoiceninja/invoiceninja source repository
 *
 * @copyright Copyright (c) 2021. Invoice Ninja LLC (https://invoiceninja.com)
 *
 * @license https://www.elastic.co/licensing/elastic-license
 */

namespace Tests\Unit;

use App\DataMapper\CompanySettings;
use App\Services\Pdf\PdfConfiguration;
use App\Services\Pdf\PdfService;
use Tests\TestCase;

/**
 *
 */
class PdfVariablesTest extends TestCase
{
    public $settings;
    
    protected function setUp(): void
    {
        parent::setUp();

        $this->settings = CompanySettings::defaults();
    }

    public function testPdfVariableDefaults()
    {
        $this->assertTrue(is_array($this->settings->pdf_variables->client_details));
    }

    public function testVendorDefaultsIncludeTheLocationName(): void
    {
        $this->assertSame('$vendor.location_name', $this->settings->pdf_variables->vendor_details[0]);
    }

    public function testLegacyVendorDefaultsAreUpgradedWithoutChangingCustomLists(): void
    {
        $legacy_vendor_details = [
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

        foreach ([
            [$legacy_vendor_details, ['$vendor.location_name', ...$legacy_vendor_details]],
            [['$vendor.name'], ['$vendor.name']],
            [[], []],
            [['$vendor.name', '$vendor.location_name'], ['$vendor.name', '$vendor.location_name']],
        ] as [$vendor_details, $expected_details]) {
            $service = (new \ReflectionClass(PdfService::class))->newInstanceWithoutConstructor();
            $configuration = new PdfConfiguration($service);
            $configuration->settings = CompanySettings::defaults();
            $configuration->settings->pdf_variables->vendor_details = $vendor_details;

            $configuration->setPdfVariables();

            $this->assertSame($expected_details, $configuration->pdf_variables['vendor_details']);
        }
    }
}
