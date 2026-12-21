<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Product;
use App\Models\Sale;
use App\Models\User;
use App\Models\Variant;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class SaleCustomerValidationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::table('sales', function (Blueprint $table) {
            if (!Schema::hasColumn('sales', 'user_id')) {
                $table->unsignedBigInteger('user_id')->nullable();
            }
            if (!Schema::hasColumn('sales', 'queue_number')) {
                $table->unsignedInteger('queue_number')->nullable();
            }
        });
    }

    private function seedFixtures(): array
    {
        $admin = User::factory()->create(['role' => 'Admin']);
        $cashier = User::factory()->create(['role' => 'User']);
        $customer = Customer::create(['name' => 'Pelanggan Terdaftar']);
        $product = Product::create([
            'name'           => 'Produk Uji',
            'normal_price'   => 100000,
            'customer_price' => 90000,
        ]);
        $variant = Variant::create([
            'product_id' => $product->id,
            'code'       => 'PRD-01',
            'name'       => 'Merah',
            'barcode'    => '9999999999',
            'stock'      => 100,
        ]);

        return [$admin, $cashier, $customer, $variant];
    }

    private function salePayload(Variant $variant, ?string $customerName): array
    {
        return [
            'date'          => today()->toDateString(),
            'time'          => '10:00:00',
            'customer_name' => $customerName,
            'status'        => 'Draft',
            'type'          => 'Offline',
            'discount'      => 0,
            'items'         => [
                [
                    'variant_id' => $variant->id,
                    'price'      => 100000,
                    'qty'        => 1,
                    'discount'   => 0,
                    'type'       => 'Sell',
                ],
            ],
        ];
    }

    public function test_cashier_store_rejects_unregistered_customer_name(): void
    {
        [, $cashier, , $variant] = $this->seedFixtures();

        $this->actingAs($cashier)
            ->post(route('cashier.sale.store'), $this->salePayload($variant, 'Nama Kustom'))
            ->assertSessionHasErrors('customer_name');

        $this->assertDatabaseCount('sales', 0);
    }

    public function test_cashier_store_accepts_registered_customer_or_empty(): void
    {
        [, $cashier, $customer, $variant] = $this->seedFixtures();

        $this->actingAs($cashier)
            ->post(route('cashier.sale.store'), $this->salePayload($variant, $customer->name))
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->actingAs($cashier)
            ->post(route('cashier.sale.store'), $this->salePayload($variant, ''))
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertDatabaseCount('sales', 2);
        $this->assertDatabaseHas('sales', ['customer_name' => $customer->name]);
        $this->assertDatabaseHas('sales', ['customer_name' => null]);
    }

    public function test_admin_sale_store_rejects_unregistered_and_accepts_registered_or_empty(): void
    {
        [$admin, , $customer, $variant] = $this->seedFixtures();

        $this->actingAs($admin)
            ->post(route('admin.sale.store'), $this->salePayload($variant, 'Pelanggan Tidak Terdaftar'))
            ->assertSessionHasErrors('customer_name');

        $this->actingAs($admin)
            ->post(route('admin.sale.store'), $this->salePayload($variant, $customer->name))
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->actingAs($admin)
            ->post(route('admin.sale.store'), $this->salePayload($variant, null))
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertDatabaseCount('sales', 2);
    }

    public function test_sale_update_rejects_unregistered_and_accepts_registered_or_empty(): void
    {
        [$admin, , $customer, $variant] = $this->seedFixtures();

        $sale = Sale::create([
            'user_id'       => $admin->id,
            'date'          => today()->toDateString(),
            'time'          => '09:00:00',
            'customer_name' => null,
            'status'        => 'Draft',
            'type'          => 'Offline',
            'discount'      => 0,
            'queue_number'  => 1,
        ]);

        $this->actingAs($admin)
            ->post(route('sale.update', $sale), $this->salePayload($variant, 'Custom Name'))
            ->assertSessionHasErrors('customer_name');

        $this->actingAs($admin)
            ->post(route('sale.update', $sale), $this->salePayload($variant, $customer->name))
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('sales', ['id' => $sale->id, 'customer_name' => $customer->name]);

        $this->actingAs($admin)
            ->post(route('sale.update', $sale), $this->salePayload($variant, ''))
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('sales', ['id' => $sale->id, 'customer_name' => null]);
    }
}
