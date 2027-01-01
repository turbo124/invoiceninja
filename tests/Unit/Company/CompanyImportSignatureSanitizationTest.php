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

namespace Tests\Unit\Company;

use App\Jobs\Company\CompanyImport;
use App\Models\Account;
use App\Models\Company;
use App\Models\User;
use ReflectionMethod;
use Tests\TestCase;

class CompanyImportSignatureSanitizationTest extends TestCase
{
    public function testImportedClientAndGroupSettingsStripUnsafeSignatureMarkup(): void
    {
        config(['ninja.disable_purify_html' => false]);

        $account = Account::factory()->create();
        $company = Company::factory()->create(['account_id' => $account->id]);
        $user = User::factory()->create([
            'account_id' => $account->id,
            'email' => 'company-import-signature-' . uniqid('', true) . '@gmail.com',
        ]);

        $import = new CompanyImport($company, $user, 'unused-location', []);
        $method = new ReflectionMethod(CompanyImport::class, 'sanitizeImportedSettingsSignature');
        $method->setAccessible(true);

        $object_settings = (object) [
            'email_signature' => '<p>Regards</p><script>alert(1)</script>',
        ];
        $array_settings = [
            'email_signature' => '<p>Regards</p><img src=x onerror=alert(1)>',
        ];

        $clean_object = $method->invoke($import, $object_settings);
        $clean_array = $method->invoke($import, $array_settings);

        $this->assertStringContainsString('<p>Regards</p>', $clean_object->email_signature);
        $this->assertStringNotContainsString('<script>', $clean_object->email_signature);
        $this->assertStringContainsString('<p>Regards</p>', $clean_array['email_signature']);
        $this->assertStringNotContainsString('onerror', $clean_array['email_signature']);
    }
}
