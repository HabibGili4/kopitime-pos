<?php

use App\Enums\OrderChannel;
use App\Enums\OrderStatus;
use App\Models\Menu;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\ShiftSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    ShiftSetting::current();
    config(['app.timezone' => 'Asia/Jakarta']);
    date_default_timezone_set('Asia/Jakarta');
});

afterEach(function () {
    Carbon::setTestNow();
});

/**
 * Helper: buat Order dapur lengkap dengan minimal 1 OrderItem.
 */
function makeKitchenOrder(array $orderOverrides = [], array $items = []): Order
{
    static $sequence = 0;
    $sequence++;

    $order = Order::create(array_merge([
        'queue_number' => 'A-'.str_pad((string) $sequence, 3, '0', STR_PAD_LEFT),
        'customer_name' => 'Pelanggan '.$sequence,
        'pager_number' => 'P-'.str_pad((string) $sequence, 2, '0', STR_PAD_LEFT),
        'order_channel' => OrderChannel::DineIn,
        'traffic_level' => 'Low',
        'time_of_day' => 'Morning',
        'weather' => 'Clear',
        'total_cups' => 1,
        'total_amount' => 22000,
        'payment_method' => 'qris_manual',
        'predicted_prep_min' => 10.0,
        'status' => OrderStatus::Preparing,
        'is_fallback' => false,
        'is_outlier' => false,
        'started_at' => now('Asia/Jakarta'),
    ], $orderOverrides));

    if ($items === []) {
        $menu = Menu::firstOrCreate(
            ['name' => 'Kopi Susu Gula Aren'],
            [
                'category' => 'Coffee',
                'price' => 22000,
                'prep_complexity' => 1,
                'is_available' => true,
            ]
        );

        OrderItem::create([
            'order_id' => $order->id,
            'menu_id' => $menu->id,
            'quantity' => 1,
            'unit_price' => 22000,
            'subtotal' => 22000,
            'notes' => null,
        ]);
    } else {
        foreach ($items as $item) {
            $menu = Menu::firstOrCreate(
                ['name' => $item['name']],
                [
                    'category' => $item['category'] ?? 'Coffee',
                    'price' => $item['price'] ?? 20000,
                    'prep_complexity' => 1,
                    'is_available' => true,
                ]
            );

            $qty = $item['quantity'] ?? 1;
            $price = $item['price'] ?? 20000;

            OrderItem::create([
                'order_id' => $order->id,
                'menu_id' => $menu->id,
                'quantity' => $qty,
                'unit_price' => $price,
                'subtotal' => $qty * $price,
                'notes' => $item['notes'] ?? null,
            ]);
        }
    }

    return $order->fresh('items.menu');
}

it('merender halaman /kitchen dengan empty state saat belum ada pesanan', function () {
    $this->get('/kitchen')
        ->assertOk()
        ->assertSee('KopiTime Kitchen')
        ->assertSee('Belum ada pesanan yang diracik')
        ->assertSee('SIAP DIAMBIL');
});

it('menampilkan pesanan preparing beserta kuantitas, nama pelanggan/pager, dan catatan item', function () {
    $order = makeKitchenOrder(
        [
            'queue_number' => 'A-015',
            'customer_name' => 'Budi',
            'pager_number' => 'P-07',
        ],
        [
            ['name' => 'Matcha Latte', 'quantity' => 2, 'notes' => 'Less ice'],
        ]
    );

    Livewire::test('kitchen.kitchen-display')
        ->assertSee('A-015')
        ->assertSee('Budi')
        ->assertSee('P-07')
        ->assertSee('2')
        ->assertSee('Matcha Latte')
        ->assertSee('Less ice');
});

it('completePreparation memanggil CompleteOrderPreparationAction dan memindahkan ke ready', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-26 09:00:00', 'Asia/Jakarta'));
    $order = makeKitchenOrder();

    Carbon::setTestNow(Carbon::parse('2026-12-26 09:10:00', 'Asia/Jakarta'));

    $component = Livewire::test('kitchen.kitchen-display')
        ->call('completePreparation', $order->id);

    $component->assertSee('SIAP DIAMBIL');

    $order->refresh();
    expect($order->status)->toBe(OrderStatus::Ready)
        ->and((float) $order->actual_prep_min)->toBe(10.0)
        ->and($order->is_outlier)->toBeFalse();
});

it('markPickedUp memindahkan pesanan ready ke completed dan menghilangkannya dari layar', function () {
    $order = makeKitchenOrder([
        'queue_number' => 'A-099',
        'status' => OrderStatus::Ready,
        'actual_prep_min' => 8.5,
        'completed_at' => now('Asia/Jakarta'),
    ]);

    $component = Livewire::test('kitchen.kitchen-display')
        ->assertSee('A-099')
        ->call('markPickedUp', $order->id);

    $component->assertDontSee('A-099');

    $order->refresh();
    expect($order->status)->toBe(OrderStatus::Completed);
});

it('menampilkan tombol "Selesaikan (Lupa Tutup)" untuk order outlier (> 60 menit)', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-26 09:00:00', 'Asia/Jakarta'));
    $order = makeKitchenOrder();

    Carbon::setTestNow(Carbon::parse('2026-12-26 10:05:00', 'Asia/Jakarta')); // 65 menit

    Livewire::test('kitchen.kitchen-display')
        ->assertSee('Selesaikan (Lupa Tutup)');
});

it('completeAsOutlier memaksa is_outlier = true walau durasi < 60 menit', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-26 09:00:00', 'Asia/Jakarta'));
    $order = makeKitchenOrder();

    Carbon::setTestNow(Carbon::parse('2026-12-26 09:25:00', 'Asia/Jakarta')); // 25 menit

    Livewire::test('kitchen.kitchen-display')
        ->call('completeAsOutlier', $order->id);

    $order->refresh();
    expect($order->status)->toBe(OrderStatus::Ready)
        ->and((float) $order->actual_prep_min)->toBe(25.0)
        ->and($order->is_outlier)->toBeTrue();
});

it('menentukan status urgency kartu berdasarkan sisa waktu', function (int $elapsedMinutes, string $expectedUrgency) {
    Carbon::setTestNow(Carbon::parse('2026-12-26 09:00:00', 'Asia/Jakarta'));
    $order = makeKitchenOrder(['predicted_prep_min' => 10.0]);

    Carbon::setTestNow(Carbon::parse('2026-12-26 09:00:00', 'Asia/Jakarta')->addMinutes($elapsedMinutes));

    $component = Livewire::test('kitchen.kitchen-display');
    expect($component->instance()->urgency($order))->toBe($expectedUrgency);
})->with([
    'safe (sisa 7 mnt)' => [3, 'safe'],
    'batas warning (sisa tepat 3 mnt)' => [7, 'warning'],
    'warning (sisa 2 mnt)' => [8, 'warning'],
    'batas overdue (sisa tepat 0 mnt)' => [10, 'overdue'],
    'overdue (telat 5 mnt)' => [15, 'overdue'],
]);
