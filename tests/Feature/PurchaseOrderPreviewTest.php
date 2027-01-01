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

use App\Factory\CompanyTokenFactory;
use App\Factory\CompanyUserFactory;
use App\Models\Design;
use App\Models\User;
use App\Utils\Traits\MakesHash;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Routing\Middleware\ThrottleRequests;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\MockAccountData;
use Tests\TestCase;

/**
 * A custom design's preview on a purchase order shows the vendor, like the real purchase order PDF.
 */
class PurchaseOrderPreviewTest extends TestCase
{
    use DatabaseTransactions;
    use MakesHash;
    use MockAccountData;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeTestData();
        $this->withoutMiddleware(ThrottleRequests::class);

        $this->vendor->name = 'Cascade Print & Paper';
        $this->vendor->save();
    }

    public function testTheDesignPreviewOfAPurchaseOrderShowsTheVendor()
    {
        $this->useStaffUser(['view_purchase_order']);

        $this->preview([
            'entity' => 'purchase_order',
            'entity_id' => $this->encodePrimaryKey($this->purchase_order->id),
            'body' => '',
        ])->assertOk()->assertSee('Cascade Print &amp; Paper', false);
    }

    public function testTheBlankPreviewShowsTheVendor()
    {
        $this->preview([])->assertOk()->assertSee('Cascade Print &amp; Paper', false);
    }

    public function testTheGeneralPreviewOfAPurchaseOrderShowsTheVendor()
    {
        $this->preview([
            'entity' => 'purchase_order',
            'entity_id' => $this->encodePrimaryKey($this->purchase_order->id),
        ], '/api/v1/preview')->assertOk()->assertSee('Cascade Print &amp; Paper', false);
    }

    public function testTheGeneralBlankPreviewOfAPurchaseOrderShowsTheVendor()
    {
        $this->preview(['entity' => 'purchase_order', 'entity_id' => '-1'], '/api/v1/preview')
            ->assertOk()->assertSee('Cascade Print &amp; Paper', false);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testPurchaseOrderPreviewRequiresViewAccess(bool $html): void
    {
        $this->useStaffUser();

        $this->preview([
            'entity' => 'purchase_order',
            'entity_id' => $this->encodePrimaryKey($this->purchase_order->id),
            'body' => '',
        ], html: $html)->assertForbidden()->assertExactJson(['message' => ctrans('texts.not_authorized')]);
    }

    #[TestWith(['/api/v1/preview/purchase_order', []])]
    #[TestWith(['/api/v1/preview', ['entity' => 'purchase_order', 'entity_id' => '-1']])]
    #[TestWith(['/api/v1/preview', ['entity' => 'invoice', 'entity_id' => '-1']])]
    public function testBlankPreviewRequiresViewAccessToTheSelectedRecord(string $url, array $data): void
    {
        $this->useStaffUser();

        $this->preview($data, $url)
            ->assertForbidden()
            ->assertExactJson(['message' => ctrans('texts.not_authorized')]);
    }

    private function useStaffUser(array $permissions = []): void
    {
        $user = User::factory()->create([
            'account_id' => $this->account->id,
            'email' => $this->faker->unique()->safeEmail(),
        ]);

        $member = CompanyUserFactory::create($user->id, $this->company->id, $this->account->id);
        $member->is_owner = false;
        $member->is_admin = false;
        $member->is_locked = false;
        $member->permissions = json_encode($permissions);
        $member->save();

        $token = CompanyTokenFactory::create($this->company->id, $user->id, $this->account->id);
        $token->is_system = true;
        $token->save();
        $this->token = $token->token;
    }

    private function preview(array $data, string $url = '/api/v1/preview/purchase_order', bool $html = true)
    {
        return $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
        ])->postJson($html ? $url.'?html=true' : $url, [
            ...$data,
            'design' => ['design' => (array) Design::find(1)->design],
        ]);
    }
}
