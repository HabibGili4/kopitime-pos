<?php

use App\Actions\CompleteOrderPreparationAction;
use App\Actions\CreatePosOrderAction;
use App\Actions\SyncWeatherAction;
use App\Enums\OrderChannel;
use App\Enums\OrderStatus;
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
    ShiftSetting::current();
    config(['app.timezone' => 'Asia/Jakarta']);
    date_default_timezone_set('Asia/Jakarta');
    Cache::flush();
});

afterEach(function () {
    Carbon::setTestNow();
});

// ═══════════════════════════════════════════════════════════════
// Helper
// ═══════════════════════════════════════════════════════════════

function tcMakeMenu(array $overrides = []): Menu
{
    return Menu::create(array_merge([
        'name' => 'Menu TC ' . random_int(1000, 9999),
        'category' => 'Kopi',
        'price' => 18000,
        'is_available' => true,
    ], $overrides));
}

function tcMakePreparingOrder(array $overrides = []): Order
{
    return Order::create(array_merge([
        'queue_number' => 'A-' . str_pad((string) random_int(1, 999), 3, '0', STR_PAD_LEFT),
        'customer_name' => 'Tester TC',
        'pager_number' => null,
        'order_channel' => OrderChannel::DineIn,
        'traffic_level' => 'Low',
        'time_of_day' => 'Morning',
        'weather' => 'Clear',
        'total_cups' => 1,
        'total_amount' => 18000,
        'payment_method' => 'cash',
        'predicted_prep_min' => 10.0,
        'actual_prep_min' => null,
        'status' => OrderStatus::Preparing,
        'is_fallback' => false,
        'is_outlier' => false,
        'started_at' => now('Asia/Jakarta'),
    ], $overrides));
}

// ═══════════════════════════════════════════════════════════════
// TC-01 — Antrean Atomik, Pager/Notes, Reset Harian & Keamanan Harga
// ═══════════════════════════════════════════════════════════════

it('TC-01: 2 transaksi di hari sama menghasilkan A-001 & A-002, reset ke A-001 besoknya', function () {
    Http::fake([
        '*/predict-prep-time' => Http::response([
            'base_prep_time_min' => 10.0,
            'model_version' => 'ml_v1',
        ], 200),
    ]);

    $coffee = tcMakeMenu(['name' => 'Es Kopi Susu', 'price' => 20000]);
    $croissant = tcMakeMenu(['name' => 'Butter Croissant', 'category' => 'Snack', 'price' => 22000]);

    $action = app(CreatePosOrderAction::class);

    // Hari 1 — transaksi pertama
    Carbon::setTestNow(Carbon::parse('2026-12-26 09:30:00', 'Asia/Jakarta'));

    $order1 = $action([
        'order_channel' => 'group_ojol',
        'payment_method' => 'qris_manual',
        'customer_name' => 'Driver Ojol',
        'pager_number' => 'GF-882',
        'items' => [
            ['menu_id' => $coffee->id, 'quantity' => 2, 'notes' => 'Less ice'],
            ['menu_id' => $croissant->id, 'quantity' => 1, 'notes' => null],
        ],
    ]);

    expect($order1->queue_number)->toBe('A-001')
        ->and($order1->pager_number)->toBe('GF-882')
        ->and($order1->total_cups)->toBe(3)
        ->and($order1->total_amount)->toBe(62000)
        ->and($order1->status)->toBe(OrderStatus::Preparing);

    // Cek pager_number & notes tersimpan akurat
    $order1->load('items.menu');
    expect($order1->items->firstWhere('menu_id', $coffee->id)->notes)->toBe('Less ice')
        ->and($order1->items->firstWhere('menu_id', $croissant->id)->notes)->toBeNull();

    // Hari 1 — transaksi kedua → A-002
    $order2 = $action([
        'order_channel' => 'dine_in',
        'payment_method' => 'cash',
        'items' => [
            ['menu_id' => $coffee->id, 'quantity' => 1],
        ],
    ]);

    expect($order2->queue_number)->toBe('A-002');

    // Hari 2 (00:05 WIB) → reset ke A-001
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

it('TC-01: total_amount dihitung dari harga database, mengabaikan manipulasi klien', function () {
    Http::fake();

    $menu = tcMakeMenu(['name' => 'Iced Americano', 'price' => 18000]);

    $order = app(CreatePosOrderAction::class)([
        'order_channel' => 'dine_in',
        'payment_method' => 'cash',
        'items' => [
            [
                'menu_id' => $menu->id,
                'quantity' => 2,
                'notes' => null,
                'unit_price' => 100, // manipulasi klien
                'subtotal' => 200,
            ],
        ],
    ]);

    expect($order->total_amount)->toBe(36000)
        ->and($order->items->first()->unit_price)->toBe(18000);
});

it('TC-01: menu tidak tersedia (is_available = false) ditolak dengan ValidationException', function () {
    Http::fake();

    $soldOut = tcMakeMenu(['name' => 'V60 Manual Brew', 'is_available' => false]);

    expect(fn () => app(CreatePosOrderAction::class)([
        'order_channel' => 'dine_in',
        'payment_method' => 'cash',
        'items' => [
            ['menu_id' => $soldOut->id, 'quantity' => 1],
        ],
    ]))->toThrow(ValidationException::class);

    expect(Order::count())->toBe(0);
});

// ═══════════════════════════════════════════════════════════════
// TC-02 — Deteksi Otomatis time_of_day & traffic_level
// ═══════════════════════════════════════════════════════════════

it('TC-02: transaksi pada jam 09:00 WIB menghasilkan time_of_day = Morning', function () {
    Http::fake([
        '*/predict-prep-time' => Http::response([
            'base_prep_time_min' => 10.0,
            'model_version' => 'ml_v1',
        ], 200),
    ]);

    Carbon::setTestNow(Carbon::parse('2026-12-26 09:00:00', 'Asia/Jakarta'));

    $menu = tcMakeMenu();

    $order = app(CreatePosOrderAction::class)([
        'order_channel' => 'dine_in',
        'payment_method' => 'cash',
        'items' => [['menu_id' => $menu->id, 'quantity' => 1]],
    ]);

    expect($order->time_of_day)->toBe('Morning');
});

it('TC-02: 0 pesanan preparing dengan 1 barista menghasilkan traffic_level = Low', function () {
    Http::fake([
        '*/predict-prep-time' => Http::response([
            'base_prep_time_min' => 10.0,
            'model_version' => 'ml_v1',
        ], 200),
    ]);

    ShiftSetting::current()->update(['active_baristas' => 1]);

    $menu = tcMakeMenu();

    $order = app(CreatePosOrderAction::class)([
        'order_channel' => 'dine_in',
        'payment_method' => 'cash',
        'items' => [['menu_id' => $menu->id, 'quantity' => 1]],
    ]);

    expect($order->traffic_level)->toBe('Low');
});

it('TC-02: 5 pesanan preparing aktif dengan 1 barista menghasilkan traffic_level = High', function () {
    Http::fake([
        '*/predict-prep-time' => Http::response([
            'base_prep_time_min' => 10.0,
            'model_version' => 'ml_v1',
        ], 200),
    ]);

    ShiftSetting::current()->update(['active_baristas' => 1]);

    // Buat 5 order preparing (ratio = 5/1 = 5.0 → High)
    for ($i = 0; $i < 5; $i++) {
        tcMakePreparingOrder();
    }

    $menu = tcMakeMenu();

    $order = app(CreatePosOrderAction::class)([
        'order_channel' => 'dine_in',
        'payment_method' => 'cash',
        'items' => [['menu_id' => $menu->id, 'quantity' => 1]],
    ]);

    expect($order->traffic_level)->toBe('High');
});

// ═══════════════════════════════════════════════════════════════
// TC-03 — Resiliensi Fallback FastAPI (total_cups = 4)
// ═══════════════════════════════════════════════════════════════

it('TC-03A: FastAPI HTTP 500 → fallback 4 * 3.0 = 12.0, is_fallback = true', function () {
    Http::fake([
        '*/predict-prep-time' => Http::response([], 500),
    ]);

    $menu = tcMakeMenu();

    $order = app(CreatePosOrderAction::class)([
        'order_channel' => 'dine_in',
        'payment_method' => 'cash',
        'items' => [['menu_id' => $menu->id, 'quantity' => 4]],
    ]);

    expect($order->is_fallback)->toBeTrue()
        ->and((float) $order->predicted_prep_min)->toBe(12.0);
});

it('TC-03B: FastAPI stub_v0 → fallback total_cups * 3.0 = 12.0, is_fallback = true', function () {
    Http::fake([
        '*/predict-prep-time' => Http::response([
            'base_prep_time_min' => 10.0,
            'model_version' => 'stub_v0',
        ], 200),
    ]);

    $menu = tcMakeMenu();

    $order = app(CreatePosOrderAction::class)([
        'order_channel' => 'dine_in',
        'payment_method' => 'cash',
        'items' => [['menu_id' => $menu->id, 'quantity' => 4]],
    ]);

    expect($order->is_fallback)->toBeTrue()
        ->and((float) $order->predicted_prep_min)->toBe(12.0);
});

it('TC-03C: FastAPI ml_v1 → 12.0 + (4-2)*1.5 = 15.0, is_fallback = false', function () {
    Http::fake([
        '*/predict-prep-time' => Http::response([
            'base_prep_time_min' => 12.0,
            'model_version' => 'ml_v1',
        ], 200),
    ]);

    $menu = tcMakeMenu();

    $order = app(CreatePosOrderAction::class)([
        'order_channel' => 'dine_in',
        'payment_method' => 'cash',
        'items' => [['menu_id' => $menu->id, 'quantity' => 4]],
    ]);

    expect($order->is_fallback)->toBeFalse()
        ->and((float) $order->predicted_prep_min)->toBe(15.0);
});

it('TC-03: FastAPI connection error → fallback 4 * 3.0 = 12.0, is_fallback = true', function () {
    Http::fake(function () {
        throw new ConnectionException('Connection refused');
    });

    $menu = tcMakeMenu();

    $order = app(CreatePosOrderAction::class)([
        'order_channel' => 'dine_in',
        'payment_method' => 'cash',
        'items' => [['menu_id' => $menu->id, 'quantity' => 4]],
    ]);

    expect($order->is_fallback)->toBeTrue()
        ->and((float) $order->predicted_prep_min)->toBe(12.0);
});

// ═══════════════════════════════════════════════════════════════
// TC-04 — Outlier (> 60 Menit) & Live MAE
// ═══════════════════════════════════════════════════════════════

it('TC-04: pesanan 12 menit → is_outlier = false; 65 menit → is_outlier = true', function () {
    // Order 1: 12 menit
    Carbon::setTestNow(Carbon::parse('2026-12-26 09:00:00', 'Asia/Jakarta'));
    $order1 = tcMakePreparingOrder();
    Carbon::setTestNow(Carbon::parse('2026-12-26 09:12:00', 'Asia/Jakarta'));
    $order1 = app(CompleteOrderPreparationAction::class)($order1);

    // Order 2: 65 menit
    Carbon::setTestNow(Carbon::parse('2026-12-26 10:00:00', 'Asia/Jakarta'));
    $order2 = tcMakePreparingOrder();
    Carbon::setTestNow(Carbon::parse('2026-12-26 11:05:00', 'Asia/Jakarta'));
    $order2 = app(CompleteOrderPreparationAction::class)($order2);

    expect($order1->is_outlier)->toBeFalse()
        ->and((float) $order1->actual_prep_min)->toBe(12.0)
        ->and($order2->is_outlier)->toBeTrue()
        ->and((float) $order2->actual_prep_min)->toBe(65.0);
});

it('TC-04: Live MAE & rata-rata waktu saji di dashboard mengecualikan outlier', function () {
    // 2 order normal + 1 outlier
    tcMakePreparingOrder([
        'queue_number' => 'A-001',
        'predicted_prep_min' => 10.0,
        'actual_prep_min' => 12.0,
        'status' => OrderStatus::Completed,
        'is_outlier' => false,
        'started_at' => Carbon::parse('2026-12-26 09:00:00', 'Asia/Jakarta'),
    ]);

    tcMakePreparingOrder([
        'queue_number' => 'A-002',
        'predicted_prep_min' => 10.0,
        'actual_prep_min' => 8.0,
        'status' => OrderStatus::Completed,
        'is_outlier' => false,
        'started_at' => Carbon::parse('2026-12-26 09:30:00', 'Asia/Jakarta'),
    ]);

    tcMakePreparingOrder([
        'queue_number' => 'A-003',
        'predicted_prep_min' => 10.0,
        'actual_prep_min' => 65.0,
        'status' => OrderStatus::Completed,
        'is_outlier' => true,
        'started_at' => Carbon::parse('2026-12-26 10:00:00', 'Asia/Jakarta'),
    ]);

    // Login admin untuk akses dashboard
    $user = \App\Models\User::create([
        'email' => 'admin@kopitime.local',
        'name' => 'Admin KopiTime',
        'password' => \Illuminate\Support\Facades\Hash::make('password'),
    ]);
    $this->actingAs($user);

    $component = Livewire::test('admin.kopitime-dashboard');
    $ml = $component->get('operationalMlKpis');

    // MAE = (|10-12| + |10-8|) / 2 = (2 + 2) / 2 = 2.0 (outlier 65 dikecualikan)
    expect($ml['live_mae'])->toBe(2.0);

    // Avg actual = (12 + 8) / 2 = 10.0 (bukan 28.3 jika outlier ikut)
    expect($ml['avg_actual'])->toBe(10.0);

    // Sample size = 2 (hanya non-outlier)
    expect($ml['sample_size'])->toBe(2);
});

// ═══════════════════════════════════════════════════════════════
// TC-05 — Sinkronisasi Cuaca 2 Musim
// ═══════════════════════════════════════════════════════════════

it('TC-05: WMO code 61 (hujan) → weather = Rainy', function () {
    Http::fake([
        '*open-meteo.com*' => Http::response([
            'current' => ['weather_code' => 61],
        ], 200),
    ]);

    $setting = app(SyncWeatherAction::class)(force: true);

    expect($setting->weather)->toBe('Rainy')
        ->and($setting->weather_synced_at)->not->toBeNull();
});

it('TC-05: WMO code 1 (cerah) → weather = Clear', function () {
    // Set ke Rainy dulu
    ShiftSetting::current()->update(['weather' => 'Rainy', 'weather_synced_at' => null]);

    Http::fake([
        '*open-meteo.com*' => Http::response([
            'current' => ['weather_code' => 1],
        ], 200),
    ]);

    $setting = app(SyncWeatherAction::class)(force: true);

    expect($setting->weather)->toBe('Clear');
});

it('TC-05: Open-Meteo HTTP 500 → tidak throw, weather terakhir dipertahankan', function () {
    ShiftSetting::current()->update(['weather' => 'Rainy', 'weather_synced_at' => null]);

    Http::fake([
        '*open-meteo.com*' => Http::response([], 500),
    ]);

    $setting = app(SyncWeatherAction::class)(force: true);

    expect($setting->weather)->toBe('Rainy');
});

// ═══════════════════════════════════════════════════════════════
// TC-06 — Proteksi Rute Admin
// ═══════════════════════════════════════════════════════════════

it('TC-06: akses /admin/kopitime tanpa login diarahkan ke /login', function () {
    auth()->logout();

    $this->get('/admin/kopitime')
        ->assertRedirect('/login');
});

it('TC-06: akses /admin/menus tanpa login diarahkan ke /login', function () {
    auth()->logout();

    $this->get('/admin/menus')
        ->assertRedirect('/login');
});

it('TC-06: setelah login, /admin/kopitime bisa diakses', function () {
    $user = \App\Models\User::create([
        'email' => 'admin@kopitime.local',
        'name' => 'Admin KopiTime',
        'password' => \Illuminate\Support\Facades\Hash::make('password'),
    ]);

    $this->actingAs($user)
        ->get('/admin/kopitime')
        ->assertStatus(200);
});