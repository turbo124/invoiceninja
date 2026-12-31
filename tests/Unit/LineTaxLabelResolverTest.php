<?php

namespace Tests\Unit;

use App\Models\Product;
use App\Services\Pdf\LineTaxLabelResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class LineTaxLabelResolverTest extends TestCase
{
    #[DataProvider('reverseTaxLabels')]
    public function testReverseTaxLabels(string $sellerCountryCode, ?float $rate, string $expected): void
    {
        $item = (object) [
            'tax_id' => (string) Product::PRODUCT_TYPE_REVERSE_TAX,
        ];

        if ($rate !== null) {
            $item->reverse_tax_rate = $rate;
        }

        $label = LineTaxLabelResolver::resolve(
            $item,
            $sellerCountryCode,
            fn (float $value): string => rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.')
        );

        $this->assertSame($expected, $label);
    }

    public static function reverseTaxLabels(): iterable
    {
        yield 'domestic UK' => ['GB', 20, 'Reverse Tax 20%'];
        yield 'domestic Germany' => ['DE', 19, 'Reverse Tax 19%'];
        yield 'domestic Singapore' => ['SG', 9, 'Reverse Tax 9%'];
        yield 'domestic Andorra' => ['AD', 4.5, 'Reverse Tax 4.5%'];
        yield 'supported cross-border' => ['DE', null, 'Reverse Tax'];
        yield 'Australia' => ['AU', null, ''];
        yield 'United States' => ['US', null, ''];
    }

    public function testOrdinaryTaxUsesTheExistingRenderer(): void
    {
        $item = (object) [
            'tax_id' => (string) Product::PRODUCT_TYPE_PHYSICAL,
            'tax_rate1' => 20,
        ];

        $this->assertNull(LineTaxLabelResolver::resolve($item, 'GB', fn (float $value): string => (string) $value));
    }
}
