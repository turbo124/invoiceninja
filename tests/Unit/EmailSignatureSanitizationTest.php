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

namespace Tests\Unit;

use App\Services\Pdf\Purify;
use Tests\TestCase;

class EmailSignatureSanitizationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['ninja.disable_purify_html' => false]);
    }

    public function test_plain_text_signature_is_unchanged(): void
    {
        $this->assertSame('Payment support', Purify::cleanEmailHtml('Payment support'));
        $this->assertSame("Kind regards,\nAccounts Team", Purify::cleanEmailHtml("Kind regards,\nAccounts Team"));
    }

    public function test_typical_html_signature_markup_is_preserved(): void
    {
        $html = '<p>Kind regards,</p><p><strong>Jane Doe</strong><br><span style="color: #333333;">Accounts</span></p><p><a href="https://example.com">example.com</a></p><p><img src="https://example.com/logo.png" alt="logo" width="120"></p>';

        $clean = Purify::cleanEmailHtml($html);

        $this->assertStringContainsString('<strong>Jane Doe</strong>', $clean);
        $this->assertStringContainsString('<br>', $clean);
        $this->assertStringContainsString('style="color: #333333"', $clean);
        $this->assertStringContainsString('href="https://example.com"', $clean);
        $this->assertStringContainsString('src="https://example.com/logo.png"', $clean);
    }

    public function test_mailto_tel_and_relative_urls_are_preserved(): void
    {
        $html = '<p><a href="mailto:accounts@example.com">accounts@example.com</a></p><p><a href="tel:+15551212">+1 555 1212</a></p><p><img src="/storage/logo.png" alt="logo"></p>';

        $clean = Purify::cleanEmailHtml($html);

        $this->assertStringContainsString('href="mailto:accounts@example.com"', $clean);
        $this->assertStringContainsString('href="tel:+15551212"', $clean);
        $this->assertStringContainsString('src="/storage/logo.png"', $clean);
    }

    public function test_script_and_event_handlers_are_stripped(): void
    {
        $clean = Purify::cleanEmailHtml('<p>Hi</p><img src=x onerror=alert(1)><script>alert(1)</script>');

        $this->assertStringContainsString('<p>Hi</p>', $clean);
        $this->assertStringNotContainsString('<script>', $clean);
        $this->assertStringNotContainsString('onerror', $clean);
        $this->assertStringNotContainsString('alert(1)', $clean);
    }

    public function test_javascript_href_is_stripped(): void
    {
        $clean = Purify::cleanEmailHtml('<a href="javascript:alert(1)">click</a>');

        $this->assertStringNotContainsString('javascript:', $clean);
        $this->assertStringContainsString('click', $clean);
    }

    public function test_protocol_relative_urls_are_stripped(): void
    {
        $clean = Purify::cleanEmailHtml('<img src="//evil.example/logo.png" alt="logo">');

        $this->assertStringNotContainsString('evil.example', $clean);
    }

    public function test_null_signature_becomes_empty_string(): void
    {
        $this->assertSame('', Purify::cleanEmailHtml(null));
    }

    public function test_disable_purify_html_is_honored(): void
    {
        config(['ninja.disable_purify_html' => true]);

        $html = '<p>Hi</p><script>alert(1)</script>';

        $this->assertSame($html, Purify::cleanEmailHtml($html));
    }
}
