<?php

use App\Actions\Order\CreatePosOrderAction;
use App\Actions\Shift\SyncWeatherAction;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Models\Menu;
use App\Models\Order;
use App\Models\ShiftSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    Http::preventStrayRequests();
    ShiftSetting::current();
});

afterEach(function () {
    Carbon::setTestNow();
});

it('generates sequential queue numbers, saves pager_number and item notes, and resets daily', function () {
    Http::fake([
        '*/predict-prep-time' => Http::response([
            'base_prep_time_min' => 12.0,
            'model_version' => 'ml_v1',
        ], 200),
    ]);

    $coffee = Menu::create([
        'name' => 'Kopi Susu Gula Aren',
        'category' => 'Kopi',
        'price' => 22000,
        'is_available' => true,
    ]);

    $croissant = Menu::create([
        'name' => 'Butter Croissant',
        'category' => 'Snack',
        'price' => 20000,
        'is_available' => true,
    ]);

    $action = app(CreatePosOrderAction::class);

    // Hari 1 - Transaksi 1 (3 cup: 12.0 + (3 - 2) * 1.5 = 13.5 menit)
    Carbon::setTestNow(Carbon::parse('2026-12-26 09:30:00', 'Asia/Jakarta'));

    $order1 = $action([
        'order_channel' => 'group_ojol',
        'payment_method' => 'qris_manual',
        'customer_name' => 'Driver Grab',
        'pager_number' => 'GF-882',
        'items' => [
            ['menu_id' => $coffee->id, 'quantity' => 2, 'notes' => 'Less ice'],
            ['menu_id' => $croissant->id, 'quantity' => 1, 'notes' => null],
        ],
    ]);

    expect($order1->queue_number)->toBe('A-001')
        ->and($order1->pager_number)->toBe('GF-882')
        ->and($order1->total_cups)->toBe(3)
        ->and($order1->total_amount)->toBe(64000)
        ->and((float) $order1->predicted_prep_min)->toBe(13.5)
        ->and($order1->is_fallback)->toBeFalse()
        ->and($order1->time_of_day)->toBe('Morning')
        ->and($order1->status)->toBe(OrderStatus::Preparing)
        ->and($order1->items->firstWhere('menu_id', $coffee->id)->notes)->toBe('Less ice');

    // Hari 1 - Transaksi 2 -> harus urut A-002
    $order2 = $action([
        'order_channel' => 'dine_in',
        'payment_method' => 'cash',
        'items' => [
            ['menu_id' => $coffee->id, 'quantity' => 1],
        ],
    ]);

    expect($order2->queue_number)->toBe('A-002');

    // Hari 2 (00:05 WIB) -> nomor antrean otomatis reset ke A-001
    Carbon::setTestNow(Carbon::parse('2026-12-27 00:05:00', 'Asia/Jakarta'));

    $orderNextDay = $action([
        'order_channel' => 'takeaway',
        'payment_method' => 'debit',
        'items' => [
            ['menu_id' => $croissant->id, 'quantity' => 1],
        ],
    ]);

    expect($orderNextDay->queue_number)->toBe('A-001');
});

it('ignores client price manipulation and rejects unavailable menu items', function () {
    Http::fake();

    $activeMenu = Menu::create([
        'name' => 'Iced Americano',
        'category' => 'Kopi',
        'price' => 18000,
        'is_available' => true,
    ]);

    $soldOutMenu = Menu::create([
        'name' => 'V60 Manual Brew',
        'category' => 'Kopi',
        'price' => 25000,
        'is_available' => false,
    ]);

    $action = app(CreatePosOrderAction::class);

    // Manipulasi unit_price dari klien harus diabaikan
    $order = $action([
        'order_channel' => 'dine_in',
        'payment_method' => 'cash',
        'items' => [
            ['menu_id' => $activeMenu->id, 'quantity' => 2, 'unit_price' => 100],
        ],
    ]);

    expect($order->total_amount)->toBe(36000)
        ->and($order->items->first()->unit_price)->toBe(18000);

    // Menu habis (is_available = false) wajib ditolak
    expect(fn () => $action([
        'order_channel' => 'dine_in',
        'payment_method' => 'cash',
        'items' => [
            ['menu_id' => $soldOutMenu->id, 'quantity' => 1],
        ],
    ]))->toThrow(ValidationException::class);
});

it('falls back gracefully when FastAPI fails or returns stub_v0', function () {
    Http::fake([
        '*/predict-prep-time' => Http::sequence()
            ->whenEmpty(fn () => throw new ConnectionException('Connection refused')),
    ]);

    // Sequence berurutan: 1) ConnectionException, 2) stub_v0
    Http::fake([
        '*/predict-prep-time' => Http::sequence()
            ->pushStatus(500)
            ->push(['base_prep_time_min' => 10.0, 'model_version' => 'stub_v0'], 200),
    ]);

    $menu = Menu::create([
        'name' => 'Matcha Latte',
        'category' => 'Non-Kopi',
        'price' => 25000,
        'is_available' => true,
    ]);

    $action = app(CreatePosOrderAction::class);

    // Respons 1: HTTP 500 -> fallback 4 * 3.0 = 12.0 menit
    $orderOffline = $action([
        'order_channel' => 'dine_in',
        'payment_method' => 'cash',
        'items' => [['menu_id' => $menu->id, 'quantity' => 4]],
    ]);

    expect($orderOffline->is_fallback)->toBeTrue()
        ->and((float) $orderOffline->predicted_prep_min)->toBe(12.0);

    // Respons 2: stub_v0 -> tetap ditandai is_fallback = true (2 * 3.0 = 6.0 menit)
    $orderStub = $action([
        'order_channel' => 'takeaway',
        'payment_method' => 'cash',
        'items' => [['menu_id' => $menu->id, 'quantity' => 2]],
    ]);

    expect($orderStub->is_fallback)->toBeTrue()
        ->and((float) $orderStub->predicted_prep_min)->toBe(6.0);
});

it('syncs weather from Open-Meteo API using sequence and preserves previous value on error', function () {
    Http::fake([
        '*open-meteo.com*' => Http::sequence()
            ->push(['current' => ['weather_code' => 63]], 200) // 1. Hujan -> Rainy
            ->push([], 500)                                    // 2. Gagal -> Pertahankan Rainy
            ->push(['current' => ['weather_code' => 1]], 200), // 3. Cerah -> Clear
    ]);

    $syncWeather = app(SyncWeatherAction::class);

    $setting = $syncWeather(force: true);
    expect($setting->weather)->toBe('Rainy')
        ->and($setting->weather_synced_at)->not->toBeNull();

    $settingAfterFail = $syncWeather(force: true);
    expect($settingAfterFail->weather)->toBe('Rainy')
        ->and(Cache::has('weather_sync_backoff'))->toBeTrue();

    // Backoff aktif selama 5 menit; hapus agar request berikutnya diuji.
    Cache::forget('weather_sync_backoff');

    $settingClear = $syncWeather(force: true);
    expect($settingClear->weather)->toBe('Clear');
});

it('rejects underpaid cash checkout and completes valid checkout via /pos Livewire component', function () {
    Http::fake([
        '*open-meteo.com*' => Http::response(['current' => ['weather_code' => 0]], 200),
        '*/predict-prep-time' => Http::response([
            'base_prep_time_min' => 11.0,
            'model_version' => 'ml_v1',
        ], 200),
    ]);

    $menu = Menu::create([
        'name' => 'Caffè Latte',
        'category' => 'Kopi',
        'price' => 24000,
        'is_available' => true,
    ]);

    // 1. Uji uang tunai kurang (Rp 40.000 untuk tagihan Rp 48.000) -> ditolak & tidak membuat Order
    Livewire::test('cashier.cashier-terminal')
        ->assertStatus(200)
        ->assertSee('Caffè Latte')
        ->call(
            'checkout',
            [['menu_id' => $menu->id, 'quantity' => 2, 'notes' => 'Extra hot']],
            'dine_in',
            'cash',
            'Budi',
            'P-05',
            40000,
            true
        )
        ->assertSet('showSuccessModal', false)
        ->assertSet('checkoutError', 'Nominal uang tunai kurang dari total tagihan.');

    expect(Order::count())->toBe(0);

    // 2. Uji uang tunai cukup (Rp 50.000 untuk tagihan Rp 48.000) -> sukses & kembalian Rp 2.000
    Livewire::test('cashier.cashier-terminal')
        ->call(
            'checkout',
            [['menu_id' => $menu->id, 'quantity' => 2, 'notes' => 'Extra hot']],
            'dine_in',
            'cash',
            'Budi',
            'P-05',
            50000,
            true
        )
        ->assertSet('showSuccessModal', true)
        ->assertSet('lastOrder.queue_number', 'A-001')
        ->assertSet('lastOrder.pager_number', 'P-05')
        ->assertSet('lastOrder.change', 2000)
        ->assertSet('activeOrdersCount', 1);

    expect(Order::count())->toBe(1);
});

it('provides PaymentMethod enum values and labels', function () {
    $methods = collect(PaymentMethod::cases())
        ->mapWithKeys(fn (PaymentMethod $method) => [$method->value => $method->label()])
        ->all();

    expect($methods)->toBe([
        'cash' => 'Tunai',
        'qris_manual' => 'QRIS',
        'debit' => 'Debit',
    ]);
});
