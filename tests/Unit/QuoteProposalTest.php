<?php

namespace Tests\Unit;

use App\Models\Quote;
use App\Services\Quote\QuoteProposal;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class QuoteProposalTest extends TestCase
{
    private function offer(): Quote
    {
        $quote = new Quote();
        $quote->line_items = array_map(fn ($id, $optional) => (object) ['quote_item_id' => $id, 'is_optional' => $optional], ['base', 'a-design', 'a-build', 'b', 'extra'], [false, true, true, true, true]);
        $quote->proposal = [
            'schema_version' => 1, 'layout' => 'comparison', 'title' => 'Offer', 'introduction' => '',
            'groups' => [[
                'id' => 'packages', 'title' => 'Website', 'description' => '', 'selection' => 'single',
                'required' => true, 'max_selections' => null, 'default_option_ids' => ['a'],
                'recommended_option_id' => 'b', 'presentation' => 'comparison', 'features' => [],
                'options' => [
                    ['id' => 'a', 'title' => 'Essential', 'description' => '', 'item_ids' => ['a-design', 'a-build'], 'features' => []],
                    ['id' => 'b', 'title' => 'Growth', 'description' => '', 'item_ids' => ['b'], 'features' => []],
                ],
            ]],
        ];

        return $quote;
    }

    public function testDefaultsAndPackageSwitchingPreserveIndependentExtras(): void
    {
        $quote = $this->offer();
        $service = app(QuoteProposal::class);
        $this->assertSame($quote->proposal, $service->validate($quote->proposal, $quote->line_items));
        $this->assertSame([1, 2], $service->defaults($quote));
        $this->assertSame([4, 3], $service->choose($quote, [1, 2, 4], 'b'));
        $service->assertSelection($quote, [1, 2, 4]);
        $this->assertSame([4], $service->choose($quote, [1, 2, 4], 'a'));
    }

    public function testEmptyPreviewIsAllowedButRequiredConfirmationIsRejected(): void
    {
        $quote = $this->offer();
        app(QuoteProposal::class)->assertSelection($quote, [], complete: false);
        $this->expectException(ValidationException::class);
        app(QuoteProposal::class)->assertSelection($quote, []);
    }

    public function testPartialPackagesAndMultipleExclusiveOptionsAreRejected(): void
    {
        foreach ([[1], [1, 2, 3]] as $selected) {
            try {
                app(QuoteProposal::class)->assertSelection($this->offer(), $selected);
                $this->fail('Invalid package selection was accepted.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('selected_options', $exception->errors());
            }
        }
    }

    public function testRequiredRowsAndSharedOwnershipCannotBeAssignedToPackages(): void
    {
        foreach (['base', 'a-design', 'missing'] as $invalid) {
            $quote = $this->offer();
            $configuration = $quote->proposal;
            $configuration['groups'][0]['options'][1]['item_ids'] = [$invalid];
            try {
                app(QuoteProposal::class)->validate($configuration, $quote->line_items);
                $this->fail('Invalid assignment was accepted.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('proposal.groups.0.options.1.item_ids', $exception->errors());
            }
        }
    }

    public function testMembershipSurvivesReorderingAndUnknownDefaultIsRejected(): void
    {
        $quote = $this->offer();
        $quote->line_items = array_reverse($quote->line_items);
        $this->assertSame([2, 3], app(QuoteProposal::class)->defaults($quote));
        $configuration = $quote->proposal;
        $configuration['groups'][0]['default_option_ids'] = ['missing'];
        $this->expectException(ValidationException::class);
        app(QuoteProposal::class)->validate($configuration, $quote->line_items);
    }

    public function testMultipleChoiceGroupsAllowCompleteCombinationsAndRecommendationIsNotADefault(): void
    {
        $quote = $this->offer();
        $configuration = $quote->proposal;
        $configuration['groups'][0]['selection'] = 'multiple';
        $configuration['groups'][0]['max_selections'] = 2;
        $configuration['groups'][0]['default_option_ids'] = [];
        $quote->proposal = $configuration;
        $service = app(QuoteProposal::class);
        $service->validate($configuration, $quote->line_items);
        $this->assertSame([], $service->defaults($quote));
        $selected = $service->choose($quote, [1, 2, 4], 'b');
        $this->assertSame([1, 2, 4, 3], $selected);
        $service->assertSelection($quote, $selected);
    }

    public function testConfigurationKeyOrderDoesNotInvalidateTheSameOffer(): void
    {
        $configuration = $this->offer()->proposal;
        $reordered = array_reverse($configuration, true);
        $reordered['groups'][0] = array_reverse($reordered['groups'][0], true);
        $service = app(QuoteProposal::class);
        $this->assertSame($service->revision($configuration), $service->revision($reordered));
        $reordered['groups'][0]['options'][0]['title'] = 'Changed scope';
        $this->assertNotSame($service->revision($configuration), $service->revision($reordered));
    }
}
