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

use App\Models\Traits\IndexableItems;
use PHPUnit\Framework\TestCase;
use stdClass;

class IndexableItemsTest extends TestCase
{
    public function testIsOptionalIsSerializedAsABoolean(): void
    {
        $optionalItem = new stdClass();
        $optionalItem->is_optional = true;

        $defaultItem = new stdClass();

        $model = new class () {
            use IndexableItems;

            /** @var array<int, object> */
            public array $line_items = [];
        };

        $model->line_items = [$optionalItem, $defaultItem];

        $items = $model->indexLineItems();

        $this->assertTrue($items[0]['is_optional']);
        $this->assertFalse($items[1]['is_optional']);
    }
}
