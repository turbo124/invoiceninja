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

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Company;
use App\Models\Project;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\MockAccountData;
use Tests\TestCase;

class ProjectAssignmentValidationTest extends TestCase
{
    use DatabaseTransactions;
    use MockAccountData;

    private Client $other_client;

    protected function setUp(): void
    {
        parent::setUp();
        $this->makeTestData();

        $this->other_client = Client::factory()->create([
            'user_id' => $this->user->id,
            'company_id' => $this->company->id,
        ]);

        $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
        ]);
    }

    public function testCreditProjectMustBelongToTheSubmittedClient(): void
    {
        $this->postJson('/api/v1/credits', [
            'client_id' => $this->other_client->hashed_id,
            'project_id' => $this->project->hashed_id,
        ])->assertUnprocessable()->assertJsonValidationErrors('project_id');

        $this->postJson('/api/v1/credits', [
            'client_id' => $this->client->hashed_id,
            'project_id' => $this->project->hashed_id,
        ])->assertOk()->assertJsonPath('data.project_id', $this->project->hashed_id);
    }

    public function testCreditAndQuoteProjectUpdatesUseTheStoredClient(): void
    {
        $other_project = Project::factory()->create([
            'user_id' => $this->user->id,
            'company_id' => $this->company->id,
            'client_id' => $this->other_client->id,
        ]);

        foreach (['credits' => $this->credit, 'quotes' => $this->quote] as $resource => $entity) {
            $url = "/api/v1/{$resource}/{$entity->hashed_id}";

            $this->putJson($url, ['project_id' => $other_project->hashed_id])
                ->assertUnprocessable()->assertJsonValidationErrors('project_id');

            $this->putJson($url, ['project_id' => $this->project->hashed_id])
                ->assertOk()->assertJsonPath('data.project_id', $this->project->hashed_id);

            $this->putJson($url, ['project_id' => null])
                ->assertOk()->assertJsonPath('data.project_id', '');
        }
    }

    public function testRecurringExpenseProjectMustMatchTheClientWhenProvided(): void
    {
        $data = ['frequency_id' => 5, 'project_id' => $this->project->hashed_id];

        $this->postJson('/api/v1/recurring_expenses', $data + ['client_id' => $this->other_client->hashed_id])
            ->assertUnprocessable()->assertJsonValidationErrors('project_id');

        foreach ([[], ['client_id' => null], ['client_id' => $this->client->hashed_id]] as $client) {
            $this->postJson('/api/v1/recurring_expenses', $data + $client)
                ->assertOk()
                ->assertJsonPath('data.project_id', $this->project->hashed_id)
                ->assertJsonPath('data.client_id', $client['client_id'] ?? '');
        }
    }

    public function testRecurringExpenseRejectsProjectFromAnotherCompanyWithoutClient(): void
    {
        $company = Company::factory()->create(['account_id' => $this->account->id]);
        $client = Client::factory()->create([
            'user_id' => $this->user->id,
            'company_id' => $company->id,
        ]);
        $project = Project::factory()->create([
            'user_id' => $this->user->id,
            'company_id' => $company->id,
            'client_id' => $client->id,
        ]);

        $this->postJson('/api/v1/recurring_expenses', [
            'frequency_id' => 5,
            'project_id' => $project->hashed_id,
        ])->assertUnprocessable()->assertJsonValidationErrors('project_id');

        $this->putJson("/api/v1/recurring_expenses/{$this->recurring_expense->hashed_id}", [
            'project_id' => $project->hashed_id,
        ])->assertUnprocessable()->assertJsonValidationErrors('project_id');
    }

    public function testRecurringExpenseUpdateDistinguishesOmittedAndClearedIds(): void
    {
        $this->recurring_expense->update(['client_id' => $this->other_client->id]);
        $url = "/api/v1/recurring_expenses/{$this->recurring_expense->hashed_id}";

        $this->putJson($url, ['project_id' => $this->project->hashed_id])
            ->assertUnprocessable()->assertJsonValidationErrors('project_id');

        $this->putJson($url, [
            'client_id' => null,
            'project_id' => $this->project->hashed_id,
        ])->assertOk()
            ->assertJsonPath('data.client_id', '')
            ->assertJsonPath('data.project_id', $this->project->hashed_id);

        $this->putJson($url, ['client_id' => $this->other_client->hashed_id])
            ->assertUnprocessable()->assertJsonValidationErrors('project_id');

        $this->putJson($url, [
            'client_id' => $this->other_client->hashed_id,
            'project_id' => null,
        ])->assertOk()
            ->assertJsonPath('data.client_id', $this->other_client->hashed_id)
            ->assertJsonPath('data.project_id', '');
    }

    public function testRecurringExpenseCanChangeClientAndProjectTogether(): void
    {
        $this->recurring_expense->update(['client_id' => $this->other_client->id]);
        $url = "/api/v1/recurring_expenses/{$this->recurring_expense->hashed_id}";

        $this->putJson($url, [
            'client_id' => $this->client->hashed_id,
            'project_id' => $this->project->hashed_id,
        ])->assertOk()
            ->assertJsonPath('data.client_id', $this->client->hashed_id)
            ->assertJsonPath('data.project_id', $this->project->hashed_id);

        $this->putJson($url, [
            'client_id' => $this->other_client->hashed_id,
            'project_id' => $this->project->hashed_id,
        ])->assertUnprocessable()->assertJsonValidationErrors('project_id');

        $this->assertSame($this->client->id, $this->recurring_expense->fresh()->client_id);
    }
}
