<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Product;
use App\Models\Sale;
use App\Models\User;
use App\Models\Variant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class SaleTotalConsistencyTest extends TestCase
{
    use RefreshDatabase;

    private function seedSaleWithDiscount(): array
    {
        $admin = User::factory()->create(['role' => 'Admin']);
        $customer = Customer::create(['name' => 'Pelanggan Uji']);
        $product = Product::create([
            'name'           => 'Atlas Idaman',
            'normal_price'   => 60000,
            'customer_price' => 60000,
        ]);
        $variant = Variant::create([
            'product_id' => $product->id,
            'code'       => 'AS-IDM-01',
            'name'       => 'OST 01',
            'barcode'    => '1234567890',
            'stock'      => 500,
        ]);

        $today = today()->toDateString();

        $sale = Sale::create([
            'user_id'       => $admin->id,
            'date'          => $today,
            'time'          => '16:16:00',
            'customer_name' => $customer->name,
            'status'        => 'Fixed',
            'type'          => 'Offline',
            'discount'      => 200000,
            'queue_number'  => 1,
        ]);

        // Subtotal = 47,125,000; Diskon Tambahan = 200,000; Expected final total = 46,925,000
        $sale->items()->create([
            'variant_id' => $variant->id,
            'price'      => 60000,
            'discount'   => 0,
            'qty'        => 200,
            'type'       => 'Sell',
        ]);
        $sale->items()->create([
            'variant_id' => $variant->id,
            'price'      => 3512500,
            'discount'   => 0,
            'qty'        => 10,
            'type'       => 'Sell',
        ]);

        return [$admin, $customer, $sale];
    }

    public function test_all_controllers_return_consistent_sale_total_with_additional_discount(): void
    {
        [$admin, $customer] = $this->seedSaleWithDiscount();
        $expectedTotal = 46925000;

        // 1. Customer index (feeds Detail Pelanggan popup)
        $this->actingAs($admin)
            ->get(route('admin.customer.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Admin/Customer/Index')
                ->where('customers.data.0.total_omzet', fn ($v) => (float) $v === (float) $expectedTotal)
                ->where('customers.data.0.sales.0.total', fn ($v) => (float) $v === (float) $expectedTotal)
            );

        // 2. Customer show
        $this->actingAs($admin)
            ->get(route('admin.customer.show', $customer))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Admin/Customer/Show')
                ->where('total_omzet', fn ($v) => (float) $v === (float) $expectedTotal)
                ->where('sales.0.total', fn ($v) => (float) $v === (float) $expectedTotal)
            );

        // 3. Sale index
        $this->actingAs($admin)
            ->get(route('sale.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Admin/Sale/Index')
                ->where('today_sales.0.total', fn ($v) => (float) $v === (float) $expectedTotal)
            );

        // 4. Dashboard
        $this->actingAs($admin)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Admin/Dashboard')
                ->where('stats.omzet_today', fn ($v) => (float) $v === (float) $expectedTotal)
                ->where('stats.omzet_this_month', fn ($v) => (float) $v === (float) $expectedTotal)
                ->where('recent_sales.0.total', fn ($v) => (float) $v === (float) $expectedTotal)
            );

        // 5. Report
        $this->actingAs($admin)
            ->get(route('admin.report.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Admin/Report/Index')
                ->where('summary.total_omzet', fn ($v) => (float) $v === (float) $expectedTotal)
                ->where('omzet_per_day.0.total', fn ($v) => (float) $v === (float) $expectedTotal)
            );
    }
}
