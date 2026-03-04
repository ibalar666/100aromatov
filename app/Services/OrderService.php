<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Order;
use App\Models\ProductVariant;
use App\Models\PromoCode;
use App\Models\Setting;
use Illuminate\Support\Facades\DB;

class OrderService
{
    public function __construct(
        private readonly TelegramService $telegramService,
    ) {}

    /**
     * @param array{phone: string, email: ?string, promo_code: ?string, items: array<int, array{variant_id: int, qty: int}>} $data
     */
    public function create(array $data): Order
    {
        return DB::transaction(function () use ($data) {
            $settings = Setting::getSettings();

            $variantIds = array_column($data['items'], 'variant_id');
            $variants = ProductVariant::with('product')
                ->whereIn('id', $variantIds)
                ->where('is_active', true)
                ->get()
                ->keyBy('id');

            $totalUsd = 0.0;
            foreach ($data['items'] as $item) {
                $variant = $variants->get($item['variant_id']);
                $totalUsd += (float) $variant->final_price_usd * $item['qty'];
            }

            $discountUsd = 0.0;
            $promoCode = null;

            if (! empty($data['promo_code'])) {
                $promoCode = PromoCode::active()
                    ->where('code', $data['promo_code'])
                    ->first();

                if ($promoCode && (! $promoCode->min_order_usd || $totalUsd >= $promoCode->min_order_usd)) {
                    $discountUsd = (float) $promoCode->calculateDiscount($totalUsd);
                }
            }

            $finalUsd = max(0.0, $totalUsd - $discountUsd);
            $finalByn = $settings->convertUsdToByn($finalUsd);

            $order = Order::create([
                'user_id' => auth()->id(),
                'status' => 'new',
                'total_usd' => $finalUsd,
                'total_byn' => $finalByn,
                'promo_code' => $promoCode?->code,
                'discount_usd' => $discountUsd > 0 ? $discountUsd : null,
                'phone' => $data['phone'],
                'email' => $data['email'] ?? null,
            ]);

            foreach ($data['items'] as $item) {
                $variant = $variants->get($item['variant_id']);
                $priceByn = $settings->convertUsdToByn((float) $variant->final_price_usd);

                $order->items()->create([
                    'name_snapshot' => $variant->product->name_ru,
                    'sku_snapshot' => $variant->sku,
                    'qty' => $item['qty'],
                    'price_byn_snapshot' => $priceByn,
                ]);
            }

            $order->load('items');

            $this->telegramService->notifyNewOrder($order);

            return $order;
        });
    }
}
