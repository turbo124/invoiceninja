<?php

namespace App\Services\Quote;

use App\Models\Quote;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Configuration and scope rules; monetary calculations remain in QuoteOptions. */
class QuoteProposal
{
    public function revision(?array $configuration): ?string
    {
        if ($configuration === null) {
            return null;
        }
        $canonicalize = function (array $value) use (&$canonicalize): array {
            if (! array_is_list($value)) {
                ksort($value);
            }

            return array_map(fn ($item) => is_array($item) ? $canonicalize($item) : $item, $value);
        };

        return hash('sha256', json_encode($canonicalize($configuration), JSON_THROW_ON_ERROR));
    }

    public function validate(array $configuration, array $items): array
    {
        $configuration = Validator::make(['proposal' => $configuration], [
            'proposal' => ['array:schema_version,layout,title,introduction,groups'],
            'proposal.schema_version' => ['required', 'integer', Rule::in([1])],
            'proposal.layout' => ['required', Rule::in(['classic', 'comparison', 'cards'])],
            'proposal.title' => ['present', 'nullable', 'string', 'max:250'],
            'proposal.introduction' => ['present', 'nullable', 'string', 'max:10000'],
            'proposal.groups' => ['present', 'array', 'max:10'],
            'proposal.groups.*' => ['array:id,title,description,selection,required,max_selections,default_option_ids,recommended_option_id,presentation,features,options'],
            'proposal.groups.*.id' => ['required', 'string', 'max:100', 'distinct:strict'],
            'proposal.groups.*.title' => ['required', 'string', 'max:250'],
            'proposal.groups.*.description' => ['present', 'nullable', 'string', 'max:2000'],
            'proposal.groups.*.selection' => ['required', Rule::in(['single', 'multiple'])],
            'proposal.groups.*.required' => ['required', 'boolean'],
            'proposal.groups.*.max_selections' => ['nullable', 'integer', 'min:1', 'max:10'],
            'proposal.groups.*.presentation' => ['required', Rule::in(['comparison', 'cards', 'list'])],
            'proposal.groups.*.default_option_ids' => ['present', 'array'],
            'proposal.groups.*.default_option_ids.*' => ['string', 'max:100'],
            'proposal.groups.*.recommended_option_id' => ['nullable', 'string', 'max:100'],
            'proposal.groups.*.features' => ['present', 'array', 'max:30'],
            'proposal.groups.*.features.*' => ['array:id,label'],
            'proposal.groups.*.features.*.id' => ['required', 'string', 'max:100'],
            'proposal.groups.*.features.*.label' => ['required', 'string', 'max:250'],
            'proposal.groups.*.options' => ['required', 'array', 'min:1', 'max:10'],
            'proposal.groups.*.options.*' => ['array:id,title,description,item_ids,features'],
            'proposal.groups.*.options.*.id' => ['required', 'string', 'max:100'],
            'proposal.groups.*.options.*.title' => ['required', 'string', 'max:250'],
            'proposal.groups.*.options.*.description' => ['present', 'nullable', 'string', 'max:2000'],
            'proposal.groups.*.options.*.item_ids' => ['required', 'array', 'min:1', 'max:100'],
            'proposal.groups.*.options.*.item_ids.*' => ['required', 'string', 'max:100'],
            'proposal.groups.*.options.*.features' => ['present', 'array', 'max:30'],
            'proposal.groups.*.options.*.features.*' => [function ($attribute, $value, $fail) {
                if ($value !== null && ! is_bool($value) && ! is_string($value) && ! is_numeric($value)) {
                    $fail('Feature values must be text, a number, or a boolean.');
                } elseif (is_string($value) && mb_strlen($value) > 500) {
                    $fail('Feature values must be at most 500 characters.');
                }
            }],
        ])->validate()['proposal'];

        // HTTP middleware converts empty strings to null; keep the configuration
        // contract and its revision stable across API round trips.
        $configuration['schema_version'] = (int) $configuration['schema_version'];
        $configuration['title'] = (string) $configuration['title'];
        $configuration['introduction'] = (string) $configuration['introduction'];
        foreach ($configuration['groups'] as &$group) {
            $group['description'] = (string) $group['description'];
            $group['required'] = (bool) $group['required'];
            foreach ($group['options'] as &$option) {
                $option['description'] = (string) $option['description'];
                $option['features'] = array_map(fn ($value) => $value ?? '', $option['features']);
            }
            unset($option);
        }
        unset($group);

        foreach ($items as $item) {
            $id = data_get($item, 'quote_item_id');
            $this->ensure(is_string($id) && $id !== '' && mb_strlen($id) <= 100, 'line_items', 'Every proposal line requires a persistent quote_item_id of at most 100 characters.');
        }
        $ids = array_map(fn ($item) => data_get($item, 'quote_item_id'), $items);
        $this->ensure(count(array_filter($ids)) === count($ids) && count(array_unique($ids)) === count($ids),
            'line_items', 'Every proposal line requires a unique quote_item_id.');
        $by_id = array_combine($ids, $items);
        $assigned = [];
        $option_ids = [];

        foreach ($configuration['groups'] as $g => $group) {
            $path = "proposal.groups.$g";
            $local_ids = array_column($group['options'], 'id');
            $feature_ids = array_column($group['features'], 'id');
            $this->ensure(count(array_unique($feature_ids)) === count($feature_ids), "$path.features", 'Feature IDs must be unique within a group.');
            $maximum = $group['selection'] === 'single' ? 1 : ($group['max_selections'] ?? count($local_ids));
            $this->ensure($maximum <= count($local_ids), "$path.max_selections", 'The maximum cannot exceed the number of options.');
            $defaults = $group['default_option_ids'];
            $this->ensure(count(array_unique($defaults)) === count($defaults)
                && ! array_diff($defaults, $local_ids) && count($defaults) <= $maximum,
                "$path.default_option_ids", 'Default choices must belong to this group and obey its selection limit.');
            $this->ensure(empty($group['recommended_option_id']) || in_array($group['recommended_option_id'], $local_ids, true),
                "$path.recommended_option_id", 'The recommended option must belong to this group.');

            foreach ($group['options'] as $o => $option) {
                $this->ensure(! in_array($option['id'], $option_ids, true), "$path.options.$o.id", 'Option IDs must be unique.');
                $option_ids[] = $option['id'];
                $this->ensure(! array_diff(array_keys($option['features']), $feature_ids), "$path.options.$o.features", 'Feature values must reference this group\'s features.');

                foreach ($option['item_ids'] as $id) {
                    $this->ensure(isset($by_id[$id]) && data_get($by_id[$id], 'is_optional', false),
                        "$path.options.$o.item_ids", 'Packages can contain only existing optional items. Required work is always included.');
                    $this->ensure(! in_array($id, $assigned, true), "$path.options.$o.item_ids", 'A line item can belong to only one package.');
                    $assigned[] = $id;
                }
            }
        }

        return $configuration;
    }

    public function indexes(Quote $quote, array $item_ids): array
    {
        return array_keys(array_filter((array) $quote->line_items, fn ($item) => in_array(data_get($item, 'quote_item_id'), $item_ids, true)));
    }

    public function defaults(Quote $quote): array
    {
        $ids = [];
        foreach ($quote->proposal['groups'] ?? [] as $group) {
            foreach ($group['options'] as $option) {
                if (in_array($option['id'], $group['default_option_ids'], true)) {
                    $ids = [...$ids, ...$option['item_ids']];
                }
            }
        }

        return $this->indexes($quote, $ids);
    }

    public function assertSelection(Quote $quote, array $selected, bool $complete = true): void
    {
        foreach ($quote->proposal['groups'] ?? [] as $group) {
            $count = 0;
            foreach ($group['options'] as $option) {
                $indexes = $this->indexes($quote, $option['item_ids']);
                $included = array_intersect($indexes, $selected);
                $this->ensure(! $included || count($included) === count($indexes), 'selected_options', 'Select the complete package, including all its items.');
                $count += $included ? 1 : 0;
            }

            $maximum = $group['selection'] === 'single' ? 1 : ($group['max_selections'] ?? count($group['options']));
            $this->ensure($count <= $maximum, 'selected_options', 'Too many choices in ' . $group['title'] . '.');
            $this->ensure(! $complete || ! $group['required'] || $count > 0, 'selected_options', 'Choose an option in ' . $group['title'] . '.');
        }
    }

    public function choose(Quote $quote, array $selected, string $option_id): array
    {
        foreach ($quote->proposal['groups'] ?? [] as $group) {
            foreach ($group['options'] as $option) {
                if ($option['id'] !== $option_id) {
                    continue;
                }
                $indexes = $this->indexes($quote, $option['item_ids']);
                if (count(array_intersect($selected, $indexes)) === count($indexes)) {
                    return array_values(array_diff($selected, $indexes));
                }
                if ($group['selection'] === 'single') {
                    foreach ($group['options'] as $other) {
                        $selected = array_diff($selected, $this->indexes($quote, $other['item_ids']));
                    }
                }

                return array_values(array_unique([...$selected, ...$indexes]));
            }
        }

        throw ValidationException::withMessages(['selected_options' => 'This proposal option is no longer available.']);
    }

    public function presentation(Quote $quote, array $selected): array
    {
        $service = app(QuoteOptions::class);
        $preview = $service->preview($quote, $selected);
        $money = fn ($amount) => \App\Utils\Number::formatMoney($amount, $quote->client);
        $pricing = $this->pricing($quote);
        $groups = [];
        $assigned = [];
        foreach ($quote->proposal['groups'] ?? [] as $group) {
            foreach ($group['options'] as &$option) {
                $option['indexes'] = $this->indexes($quote, $option['item_ids']);
                $option['selected'] = count(array_intersect($selected, $option['indexes'])) === count($option['indexes']);
                $option['items'] = array_values(array_intersect_key((array) $quote->line_items, array_flip($option['indexes'])));
                $option['package_amount'] = array_sum(array_map(fn ($id) => $pricing['items'][$id]['amount'], $option['item_ids']));
                $option['price'] = $money($option['package_amount']);
                $assigned = [...$assigned, ...$option['indexes']];
            }
            unset($option);
            $groups[] = $group;
        }
        $required = [];
        $extras = [];
        foreach ($quote->line_items as $index => $item) {
            if (! data_get($item, 'is_optional', false)) {
                $required[] = $item;
            } elseif (! in_array($index, $assigned, true)) {
                $extras[] = ['index' => $index, 'item' => $item, 'selected' => in_array($index, $selected, true)];
            }
        }

        $calculator = $preview->calc();

        return [
            'configuration' => $quote->proposal,
            'pricing' => $pricing,
            'groups' => $groups,
            'required' => $required,
            'extras' => $extras,
            'total' => $money($preview->amount),
            'deposit' => $money($preview->partial),
            'subtotal' => $money($calculator->getSubTotal()),
            'discount' => $calculator->getTotalDiscount() ? $money($calculator->getTotalDiscount()) : null,
            'taxes' => $money($calculator->getTotalTaxes()),
            'surcharges' => $calculator->getTotalSurcharges() ? $money($calculator->getTotalSurcharges()) : null,
            'amount' => (float) $preview->amount,
            'partial' => (float) $preview->partial,
            'selected_options' => array_values($selected),
        ];
    }

    /** Price components in the quote's entered tax basis, before quote-wide adjustments. */
    public function pricing(Quote $quote): array
    {
        $scope = clone $quote;
        $scope->discount = 0;
        foreach ([1, 2, 3, 4] as $index) {
            $scope->{"custom_surcharge$index"} = 0;
        }
        $scope->line_items = array_map(function ($item) {
            $item = clone $item;
            $item->is_optional = false;

            return $item;
        }, (array) $quote->line_items);
        $calculated = $scope->calc()->getTempEntity();
        $money = fn ($amount) => \App\Utils\Number::formatMoney($amount, $quote->client);
        $items = [];
        foreach ($calculated->line_items as $item) {
            $items[$item->quote_item_id] = [
                'amount' => (float) $item->line_total,
                'formatted' => $money($item->line_total),
                'unit_price' => $money($item->cost),
            ];
        }

        return ['items' => $items, 'includes_tax' => (bool) $quote->uses_inclusive_taxes];
    }

    private function ensure(bool $condition, string $field, string $message): void
    {
        if (! $condition) {
            throw ValidationException::withMessages([$field => $message]);
        }
    }
}
