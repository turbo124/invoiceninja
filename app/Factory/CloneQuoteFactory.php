<?php

/**
 * quote Ninja (https://quoteninja.com).
 *
 * @link https://github.com/quoteninja/quoteninja source repository
 *
 * @copyright Copyright (c) 2022. quote Ninja LLC (https://quoteninja.com)
 *
 * @license https://www.elastic.co/licensing/elastic-license
 */

namespace App\Factory;

use App\Models\Quote;

class CloneQuoteFactory
{
    public static function create($quote, $user_id)
    {
        $clone_quote = $quote->replicate();
        $clone_quote->status_id = Quote::STATUS_DRAFT;
        $clone_quote->number = null;
        $clone_quote->date = null;
        $clone_quote->due_date = null;
        $clone_quote->partial_due_date = null;
        $clone_quote->user_id = $user_id;
        //$clone_quote->balance = $quote->amount;
        $clone_quote->amount = $quote->amount;
        $clone_quote->line_items = $quote->line_items;

        $clone_quote->sync = null;
        $clone_quote->backup = $quote->backup?->forClone();
        if ($quote->hasProposal()) {
            $items = $quote->backup?->option_selection['line_items'] ?? $quote->line_items;
            $mapping = [];
            $clone_quote->line_items = array_map(function ($item) use (&$mapping) {
                $item = (object) (array) $item;
                $old_id = $item->quote_item_id;
                $item->quote_item_id = (string) \Illuminate\Support\Str::uuid();
                $mapping[$old_id] = $item->quote_item_id;

                return $item;
            }, (array) $items);
            $configuration = $quote->proposal;
            foreach ($configuration['groups'] as &$group) {
                foreach ($group['options'] as &$option) {
                    $option['item_ids'] = array_map(fn ($id) => $mapping[$id], $option['item_ids']);
                }
                unset($option);
            }
            unset($group);
            $clone_quote->proposal = $configuration;
            $clone_quote->partial = $quote->backup?->option_selection['partial'] ?? $quote->partial;
        }
        
        return $clone_quote;
    }
}
