<?php

namespace App\Actions\Order;

use App\Actions\Prediction\PredictPrepTimeAction;
use App\Enums\OrderChannel;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Models\DailyQueueCounter;
use App\Models\Menu;
use App\Models\Order;
use App\Models\ShiftSetting;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class CreatePosOrderAction
{
    public function __construct(
        private readonly PredictPrepTimeAction $predictPrepTime,
    ) {}

    /**
     * @param  array{
     *     items: array<int, array{menu_id: int, quantity: int, notes?: string|null}>,
     *     order_channel: string,
     *     payment_method: string,
     *     customer_name?: string|null,
     *     pager_number?: string|null
     * }  $payload
     */
    public function __invoke(array $payload): Order
    {
        $items = $payload['items'] ?? [];
        $orderChannel = (string) ($payload['order_channel'] ?? '');
        $paymentMethod = (string) ($payload['payment_method'] ?? '');
        $customerName = $payload['customer_name'] ?? null;
        $pagerNumber = $payload['pager_number'] ?? null;

        if (empty($items)) {
            throw ValidationException::withMessages([
                'items' => 'Keranjang pesanan tidak boleh kosong.',
            ]);
        }

        $channelEnum = OrderChannel::tryFrom($orderChannel)
            ?? throw ValidationException::withMessages([
                'order_channel' => 'Saluran pesanan tidak valid.',
            ]);

        $paymentMethodValidator = Validator::make(
            ['payment_method' => $paymentMethod],
            ['payment_method' => ['required', Rule::enum(PaymentMethod::class)]],
        );

        if ($paymentMethodValidator->fails()) {
            throw ValidationException::withMessages([
                'payment_method' => 'Metode pembayaran tidak valid.',
            ]);
        }

        $paymentMethodEnum = PaymentMethod::from($paymentMethod);

        $menuIds = collect($items)->pluck('menu_id')->unique()->all();
        $menus = Menu::whereIn('id', $menuIds)->get()->keyBy('id');

        $preparedItems = [];
        $totalCups = 0;
        $totalAmount = 0;

        foreach ($items as $item) {
            $menuId = (int) ($item['menu_id'] ?? 0);
            $quantity = (int) ($item['quantity'] ?? 0);
            $notes = isset($item['notes']) && trim((string) $item['notes']) !== ''
                ? mb_substr(trim((string) $item['notes']), 0, 255)
                : null;

            $menu = $menus->get($menuId);

            if (! $menu) {
                throw ValidationException::withMessages([
                    'items' => 'Menu yang dipilih tidak ditemukan.',
                ]);
            }

            if (! $menu->is_available) {
                throw ValidationException::withMessages([
                    'items' => "Menu \"{$menu->name}\" sedang habis dan tidak dapat dipesan.",
                ]);
            }

            if ($quantity < 1) {
                throw ValidationException::withMessages([
                    'items' => "Jumlah pesanan untuk \"{$menu->name}\" minimal 1.",
                ]);
            }

            $unitPrice = $menu->price;
            $subtotal = $unitPrice * $quantity;

            $preparedItems[] = [
                'menu_id' => $menu->id,
                'quantity' => $quantity,
                'unit_price' => $unitPrice,
                'subtotal' => $subtotal,
                'notes' => $notes,
            ];

            $totalCups += $quantity;
            $totalAmount += $subtotal;
        }

        $now = now('Asia/Jakarta');
        $setting = ShiftSetting::current();
        $timeOfDay = $this->resolveTimeOfDay($now);
        $trafficLevel = $this->resolveTrafficLevel($setting->active_baristas);

        $prediction = ($this->predictPrepTime)(
            trafficLevel: $trafficLevel,
            timeOfDay: $timeOfDay,
            weather: $setting->weather,
            orderChannel: $channelEnum->value,
            totalCups: $totalCups,
        );

        return DB::transaction(function () use (
            $now,
            $preparedItems,
            $channelEnum,
            $paymentMethodEnum,
            $customerName,
            $pagerNumber,
            $trafficLevel,
            $timeOfDay,
            $setting,
            $totalCups,
            $totalAmount,
            $prediction,
        ): Order {
            $today = $now->toDateString();

            DailyQueueCounter::insertOrIgnore([
                'queue_date' => $today,
                'last_number' => 0,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $counter = DailyQueueCounter::where('queue_date', $today)
                ->lockForUpdate()
                ->firstOrFail();

            $nextNumber = $counter->last_number + 1;
            $counter->update(['last_number' => $nextNumber]);

            $queueNumber = sprintf('A-%03d', $nextNumber);

            $order = Order::create([
                'queue_number' => $queueNumber,
                'customer_name' => $customerName !== null && trim($customerName) !== '' ? trim($customerName) : null,
                'pager_number' => $pagerNumber !== null && trim($pagerNumber) !== '' ? trim($pagerNumber) : null,
                'order_channel' => $channelEnum,
                'traffic_level' => $trafficLevel,
                'time_of_day' => $timeOfDay,
                'weather' => $setting->weather,
                'total_cups' => $totalCups,
                'total_amount' => $totalAmount,
                'payment_method' => $paymentMethodEnum,
                'predicted_prep_min' => $prediction['minutes'],
                'status' => OrderStatus::Preparing,
                'is_fallback' => $prediction['is_fallback'],
                'is_outlier' => false,
                'started_at' => $now,
            ]);

            $order->items()->createMany($preparedItems);

            return $order->load('items.menu');
        });
    }

    private function resolveTimeOfDay(Carbon $now): string
    {
        $hour = $now->hour;

        return match (true) {
            $hour >= 6 && $hour <= 10 => 'Morning',
            $hour >= 11 && $hour <= 14 => 'Afternoon',
            $hour >= 15 && $hour <= 18 => 'Evening',
            default => 'Night',
        };
    }

    private function resolveTrafficLevel(int $activeBaristas): string
    {
        $preparingCount = Order::where('status', OrderStatus::Preparing)->count();
        $baristas = max(1, $activeBaristas);
        $ratio = $preparingCount / $baristas;

        return match (true) {
            $ratio < 2.0 => 'Low',
            $ratio <= 4.0 => 'Medium',
            default => 'High',
        };
    }
}
