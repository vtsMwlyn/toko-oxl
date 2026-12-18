<?php

namespace Tests\Unit;

use App\Models\Sale;
use App\Models\SaleItem;
use Illuminate\Database\Eloquent\Collection;
use Tests\TestCase;

class SaleTotalCalculationTest extends TestCase
{
    public function test_calculate_total_subtracts_sale_level_discount(): void
    {
        $sale = new Sale(['discount' => 200000]);
        $sale->setRelation('items', new Collection([
            new SaleItem(['price' => 60000, 'discount' => 0, 'qty' => 200, 'type' => 'Sell']),
            new SaleItem(['price' => 1110000, 'discount' => 0, 'qty' => 10, 'type' => 'Sell']),
            new SaleItem(['price' => 240250, 'discount' => 0, 'qty' => 100, 'type' => 'Sell']),
        ]));

        // Subtotal: 12,000,000 + 11,100,000 + 24,025,000 = 47,125,000
        // Minus additional discount 200,000 = 46,925,000
        $this->assertEquals(46925000, $sale->calculateTotal());
    }

    public function test_calculate_total_handles_item_discounts_returns_and_sale_discount(): void
    {
        $sale = new Sale(['discount' => 50000]);
        $sale->setRelation('items', new Collection([
            new SaleItem(['price' => 100000, 'discount' => 10000, 'qty' => 3, 'type' => 'Sell']),   // 270,000
            new SaleItem(['price' => 50000, 'discount' => 5000, 'qty' => 1, 'type' => 'Return']),  // -45,000
        ]));

        // 270,000 - 45,000 - 50,000 = 175,000
        $this->assertEquals(175000, $sale->calculateTotal());
    }

    public function test_calculate_total_handles_null_discounts(): void
    {
        $sale = new Sale(['discount' => null]);
        $sale->setRelation('items', new Collection([
            new SaleItem(['price' => 75000, 'discount' => null, 'qty' => 2, 'type' => 'Sell']),
        ]));

        $this->assertEquals(150000, $sale->calculateTotal());
    }
}
