<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Order;
use App\Models\Setting;
use Illuminate\Support\Facades\Http;

class TelegramService
{
    public function notifyNewOrder(Order $order): void
    {
        $settings = Setting::getSettings();

        if (! $settings->telegram_bot_token || ! $settings->telegram_chat_id) {
            return;
        }

        $items = $order->items->map(fn ($item) => "{$item->name_snapshot} ({$item->sku_snapshot}) × {$item->qty}")->implode("\n");

        $text = "🛒 Новый заказ #{$order->id}\n"
            . "📞 Телефон: {$order->phone}\n"
            . ($order->email ? "📧 Email: {$order->email}\n" : '')
            . "💵 Сумма: \${$order->total_usd} / {$order->total_byn} BYN\n"
            . ($order->promo_code ? "🎟 Промокод: {$order->promo_code} (-\${$order->discount_usd})\n" : '')
            . "\nТовары:\n{$items}";

        Http::post("https://api.telegram.org/bot{$settings->telegram_bot_token}/sendMessage", [
            'chat_id' => $settings->telegram_chat_id,
            'text' => $text,
            'parse_mode' => 'HTML',
        ]);
    }
}
