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

namespace Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\MockAccountData;
use Tests\TestCase;

class ReverseInvoiceTest extends TestCase
{
    use DatabaseTransactions;
    use MockAccountData;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeTestData();
        $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
        ]);
    }

    public function testReverseIsRejectedAsASingleAndBulkAction(): void
    {
        $invoice = $this->invoice->service()->markSent()->save()->fresh();
        $id = $invoice->hashed_id;
        $before = $invoice->getAttributes();
        $credits = $invoice->client->credits()->count();

        $this->getJson("/api/v1/invoices/{$id}/reverse")
            ->assertUnprocessable()->assertJsonValidationErrors('action');
        $this->postJson('/api/v1/invoices/bulk?action=reverse', ['ids' => [$id]])
            ->assertUnprocessable()->assertJsonValidationErrors('action');

        $this->assertEquals($before, $invoice->fresh()->getAttributes());
        $this->assertSame($credits, $invoice->client->credits()->count());
    }
}
