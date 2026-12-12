<?php

namespace Tests\Feature;

use App\Models\Quote;
use App\Services\Quote\QuoteProposal;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\MockAccountData;
use Tests\TestCase;

class QuoteProposalApiTest extends TestCase
{
    use DatabaseTransactions;
    use MockAccountData;

    protected function setUp(): void
    {
        parent::setUp();
        Model::reguard();
        $this->makeTestData();
        $this->withHeaders(['X-API-SECRET' => config('ninja.api_secret'), 'X-API-TOKEN' => $this->token]);
    }

    private function payload(): array
    {
        return [
            'client_id' => $this->client->hashed_id,
            'date' => now()->format('Y-m-d'), 'due_date' => now()->addMonth()->format('Y-m-d'),
            'discount' => 0, 'partial' => 500, 'tax_rate1' => 10, 'tax_name1' => 'GST',
            'line_items' => [
                ['quote_item_id' => 'base', 'product_key' => 'Required discovery', 'quantity' => 1, 'cost' => 100, 'is_optional' => false],
                ['quote_item_id' => 'a', 'product_key' => 'Essential design', 'quantity' => 1, 'cost' => 40, 'is_optional' => true],
                ['quote_item_id' => 'b', 'product_key' => 'Growth design', 'quantity' => 1, 'cost' => 90, 'is_optional' => true],
                ['quote_item_id' => 'extra', 'product_key' => 'Training', 'quantity' => 1, 'cost' => 15, 'is_optional' => true],
            ],
            'proposal' => [
                'schema_version' => 1, 'layout' => 'comparison', 'title' => 'Your project', 'introduction' => '',
                'groups' => [[
                    'id' => 'packages', 'title' => 'Packages', 'description' => '', 'selection' => 'single', 'required' => true,
                    'max_selections' => null, 'presentation' => 'comparison', 'default_option_ids' => ['essential'], 'recommended_option_id' => 'growth', 'features' => [],
                    'options' => [
                        ['id' => 'essential', 'title' => 'Essential', 'description' => '', 'item_ids' => ['a'], 'features' => []],
                        ['id' => 'growth', 'title' => 'Growth', 'description' => '', 'item_ids' => ['b'], 'features' => []],
                    ],
                ]],
            ],
        ];
    }

    public function testConfigurationAndMembershipSurviveSaveReloadAndLegacyUpdates(): void
    {
        $this->withoutExceptionHandling();
        $payload = $this->payload();
        $response = $this->postJson('/api/v1/quotes', $payload)->assertStatus(200);
        $id = $response->json('data.id');
        $this->assertSame($payload['proposal'], $response->json('data.proposal'));
        $this->assertSame('base', $response->json('data.line_items.0.quote_item_id'));
        $this->putJson("/api/v1/quotes/$id", ['private_notes' => 'Internal only'])->assertOk()->assertJsonPath('data.proposal.groups.0.options.0.item_ids', ['a']);
        $this->getJson("/api/v1/quotes/$id")->assertOk()->assertJsonPath('data.proposal.title', 'Your project');
        $this->postJson('/api/v1/quotes/proposal/preview', [...$payload, 'id' => $id])->assertOk();
    }

    public function testUnsavedPreviewUsesServerPricesAndDoesNotPersist(): void
    {
        $before = Quote::count();
        $payload = $this->payload();
        $this->postJson('/api/v1/quotes/proposal/preview', [...$payload, 'selected_options' => [2, 3]])
            ->assertOk()->assertJsonPath('data.amount', 225.5)->assertJsonPath('data.partial', 225.5)
            ->assertJsonPath('data.selected_options', [2, 3]);
        $this->assertSame($before, Quote::count());
    }

    public function testPreviewAndSaveRejectRequiredRowsAssignedToPackages(): void
    {
        $payload = $this->payload();
        $payload['proposal']['groups'][0]['options'][0]['item_ids'] = ['base'];
        foreach (['/api/v1/quotes/proposal/preview', '/api/v1/quotes'] as $url) {
            $this->postJson($url, $payload)->assertUnprocessable()->assertJsonValidationErrors('proposal.groups.0.options.0.item_ids');
        }
    }

    public function testPreviewRejectsAnotherCompanyClient(): void
    {
        $other = \App\Models\Company::factory()->create(['account_id' => $this->account->id]);
        $client = \App\Models\Client::factory()->create(['company_id' => $other->id, 'user_id' => $this->user->id]);
        $payload = $this->payload();
        $payload['client_id'] = $client->hashed_id;
        $this->postJson('/api/v1/quotes/proposal/preview', $payload)->assertUnprocessable()->assertJsonValidationErrors('client_id');
    }

    public function testPreviewRejectsInvalidQuoteIdentities(): void
    {
        foreach (['not-a-quote', ['unexpected']] as $id) {
            $this->postJson('/api/v1/quotes/proposal/preview', [...$this->payload(), 'id' => $id])->assertUnauthorized();
        }
    }

    public function testAuthoringPricesAllowIncompletePackagesAndKeepLineDiscountsSeparateFromQuoteAdjustments(): void
    {
        $before = Quote::count();
        $payload = $this->payload();
        $payload['proposal']['groups'][0]['options'][0]['item_ids'] = [];
        $payload['line_items'][1]['quantity'] = 2;
        $payload['line_items'][1]['discount'] = 25;
        $payload['is_amount_discount'] = false;
        $payload['discount'] = 10;
        $payload['custom_surcharge1'] = 7;

        $this->postJson('/api/v1/quotes/proposal/pricing', $payload)
            ->assertOk()->assertJsonPath('data.items.a.amount', 60)
            ->assertJsonPath('data.items.base.amount', 100)
            ->assertJsonPath('data.items.b.amount', 90)
            ->assertJsonPath('data.includes_tax', false);
        $this->assertSame($before, Quote::count());
    }

    public function testPackagePricesRemainStableWhileChoicesChangeTheQuoteTotal(): void
    {
        $payload = $this->payload();
        $saved = $this->postJson('/api/v1/quotes', $payload)->assertOk();
        $quote = Quote::query()->where('client_id', $this->client->id)->where('number', $saved->json('data.number'))->firstOrFail();
        $service = app(QuoteProposal::class);
        $original = json_encode($quote->line_items);
        foreach ([[1], [1, 3], [2, 3]] as $selection) {
            $presentation = $service->presentation($quote, $selection);
            $this->assertSame(40.0, $presentation['groups'][0]['options'][0]['package_amount']);
            $this->assertSame(90.0, $presentation['groups'][0]['options'][1]['package_amount']);
        }
        $this->assertSame(154.0, $service->presentation($quote, [1])['amount']);
        $this->assertSame(170.5, $service->presentation($quote, [1, 3])['amount']);
        $this->assertSame(225.5, $service->presentation($quote, [2, 3])['amount']);
        $this->assertSame($original, json_encode($quote->line_items));
        $this->assertSame($original, json_encode($quote->fresh()->line_items));
    }

    public function testInclusiveComponentPricesUseEnteredPricesAndNativeTaxCalculations(): void
    {
        $payload = $this->payload();
        $payload['uses_inclusive_taxes'] = true;
        $payload['line_items'][1]['cost'] = 110;
        $payload['line_items'][1]['quantity'] = 2;
        $payload['line_items'][1]['discount'] = 10;
        $payload['is_amount_discount'] = false;
        $payload['discount'] = 5;
        $payload['custom_surcharge1'] = 7;
        $this->postJson('/api/v1/quotes/proposal/pricing', $payload)
            ->assertOk()->assertJsonPath('data.items.a.amount', 198)
            ->assertJsonPath('data.includes_tax', true);
        $response = $this->postJson('/api/v1/quotes/proposal/preview', [...$payload, 'selected_options' => [1]])->assertOk();
        $this->assertStringContainsString('Included tax', $response->json('data.html'));
        $this->assertStringContainsString('data-package-price="essential"', $response->json('data.html'));
    }

    public function testEmptyDraftCanBePreviewedBeforeItemsAreAdded(): void
    {
        $payload = $this->payload();
        $payload['proposal']['groups'] = [];
        $payload['line_items'] = [];
        $this->postJson('/api/v1/quotes/proposal/preview', $payload)->assertOk()->assertJsonPath('data.amount', 0);
        $this->postJson('/api/v1/quotes/proposal/pricing', $payload)->assertOk()->assertJsonPath('data.items', []);
    }
}
