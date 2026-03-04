<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\PromoCode;
use App\Models\Setting;
use App\Services\TelegramService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CheckoutTest extends TestCase
{
    use RefreshDatabase;

    private ProductVariant $variant;

    protected function setUp(): void
    {
        parent::setUp();

        Setting::create(['usd_rate' => 3.2]);

        $brand = Brand::create([
            'slug' => 'chanel',
            'name' => 'Chanel',
            'is_active' => true,
        ]);

        $category = Category::create([
            'slug' => 'parfums',
            'name_ru' => 'Парфюмы',
            'name_by' => 'Парфумы',
            'is_active' => true,
        ]);

        $product = Product::create([
            'brand_id' => $brand->id,
            'category_id' => $category->id,
            'slug' => 'chanel-no5',
            'name_ru' => 'Chanel No.5',
            'name_by' => 'Chanel No.5',
            'is_active' => true,
        ]);

        $this->variant = ProductVariant::create([
            'product_id' => $product->id,
            'sku' => 'CN5-100',
            'price_usd' => 50.00,
            'is_active' => true,
        ]);

        $this->mock(TelegramService::class, function ($mock) {
            $mock->shouldReceive('notifyNewOrder')->zeroOrMoreTimes();
        });
    }

    public function test_creates_order_without_promo(): void
    {
        $response = $this->postJson('/checkout', [
            'phone' => '+375291234567',
            'email' => 'test@example.com',
            'items' => [
                ['variant_id' => $this->variant->id, 'qty' => 2],
            ],
        ]);

        $response->assertStatus(201)
            ->assertJsonStructure(['order_id', 'total_usd', 'total_byn']);

        $this->assertDatabaseHas('orders', [
            'phone' => '+375291234567',
            'email' => 'test@example.com',
            'total_usd' => 100.00,
            'total_byn' => 320.00,
            'promo_code' => null,
        ]);

        $this->assertDatabaseCount('order_items', 1);
        $this->assertDatabaseHas('order_items', [
            'sku_snapshot' => 'CN5-100',
            'qty' => 2,
            'price_byn_snapshot' => 160.00,
        ]);
    }

    public function test_creates_order_with_percent_promo(): void
    {
        PromoCode::create([
            'code' => 'SAVE10',
            'type' => 'percent',
            'value' => 10,
            'is_active' => true,
        ]);

        $response = $this->postJson('/checkout', [
            'phone' => '+375291234567',
            'promo_code' => 'SAVE10',
            'items' => [
                ['variant_id' => $this->variant->id, 'qty' => 1],
            ],
        ]);

        $response->assertStatus(201);

        $this->assertDatabaseHas('orders', [
            'promo_code' => 'SAVE10',
            'discount_usd' => 5.00,
            'total_usd' => 45.00,
            'total_byn' => 144.00,
        ]);
    }

    public function test_creates_order_with_fixed_promo(): void
    {
        PromoCode::create([
            'code' => 'FLAT5',
            'type' => 'fixed',
            'value' => 5,
            'is_active' => true,
        ]);

        $response = $this->postJson('/checkout', [
            'phone' => '+375291234567',
            'promo_code' => 'FLAT5',
            'items' => [
                ['variant_id' => $this->variant->id, 'qty' => 1],
            ],
        ]);

        $response->assertStatus(201);

        $this->assertDatabaseHas('orders', [
            'promo_code' => 'FLAT5',
            'discount_usd' => 5.00,
            'total_usd' => 45.00,
        ]);
    }

    public function test_ignores_inactive_promo_code(): void
    {
        PromoCode::create([
            'code' => 'INACTIVE',
            'type' => 'percent',
            'value' => 20,
            'is_active' => false,
        ]);

        $response = $this->postJson('/checkout', [
            'phone' => '+375291234567',
            'promo_code' => 'INACTIVE',
            'items' => [
                ['variant_id' => $this->variant->id, 'qty' => 1],
            ],
        ]);

        $response->assertStatus(201);

        $this->assertDatabaseHas('orders', [
            'promo_code' => null,
            'discount_usd' => null,
            'total_usd' => 50.00,
        ]);
    }

    public function test_ignores_promo_below_min_order(): void
    {
        PromoCode::create([
            'code' => 'MIN100',
            'type' => 'percent',
            'value' => 10,
            'min_order_usd' => 100.00,
            'is_active' => true,
        ]);

        $response = $this->postJson('/checkout', [
            'phone' => '+375291234567',
            'promo_code' => 'MIN100',
            'items' => [
                ['variant_id' => $this->variant->id, 'qty' => 1],
            ],
        ]);

        $response->assertStatus(201);

        $this->assertDatabaseHas('orders', [
            'promo_code' => null,
            'total_usd' => 50.00,
        ]);
    }

    public function test_validation_fails_without_phone(): void
    {
        $response = $this->postJson('/checkout', [
            'items' => [
                ['variant_id' => $this->variant->id, 'qty' => 1],
            ],
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['phone']);
    }

    public function test_validation_fails_without_items(): void
    {
        $response = $this->postJson('/checkout', [
            'phone' => '+375291234567',
            'items' => [],
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['items']);
    }

    public function test_validation_fails_with_invalid_variant(): void
    {
        $response = $this->postJson('/checkout', [
            'phone' => '+375291234567',
            'items' => [
                ['variant_id' => 9999, 'qty' => 1],
            ],
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['items.0.variant_id']);
    }

    public function test_uses_sale_price_when_available(): void
    {
        $this->variant->update(['sale_price_usd' => 40.00]);

        $response = $this->postJson('/checkout', [
            'phone' => '+375291234567',
            'items' => [
                ['variant_id' => $this->variant->id, 'qty' => 1],
            ],
        ]);

        $response->assertStatus(201);

        $this->assertDatabaseHas('orders', [
            'total_usd' => 40.00,
            'total_byn' => 128.00,
        ]);
    }
}
