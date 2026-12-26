<?php

use App\Enums\OrderChannel;
use App\Enums\OrderStatus;
use App\Models\Menu;
use App\Models\Order;
use App\Models\ShiftSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    ShiftSetting::current();
    config(['app.timezone' => 'Asia/Jakarta']);
    date_default_timezone_set('Asia/Jakarta');
    Carbon::setTestNow(Carbon::parse('2026-12-26 12:00:00', 'Asia/Jakarta'));
});

afterEach(function () {
    Carbon::setTestNow();
});

function makeDashOrder(array $overrides = []): Order
{
    return Order::create(array_merge([
        'queue_number' => 'A-' . str_pad((string) random_int(1, 999), 3, '0', STR_PAD_LEFT),
        'customer_name' => 'Tester',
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

it('merender halaman /admin/kopitime dengan status 200', function () {
    Livewire::test('admin.kopitime-dashboard')
        ->assertStatus(200)
        ->assertSee('KopiTime Manager')
        ->assertSee('Ringkasan & Insight Bisnis')
        ->assertSee('Operasional & Akurasi Prediksi')
        ->assertSee('Manajemen Menu & Stok');
});

it('redirect /admin/menus ke /login jika belum login', function () {
    auth()->logout();

    $this->get('/admin/menus')
        ->assertRedirect('/login');
});

it('redirect /admin/menus ke /admin/kopitime?tab=menus setelah login', function () {
    $user = \App\Models\User::firstOrCreate(
        ['email' => 'admin@kopitime.local'],
        ['name' => 'Admin KopiTime', 'password' => \Illuminate\Support\Facades\Hash::make('password')]
    );

    $this->actingAs($user)
        ->get('/admin/menus')
        ->assertRedirect('/admin/kopitime?tab=menus');
});

it('membaca tab operasional dari query string', function () {
    Livewire::withQueryParams(['tab' => 'operasional'])
        ->test('admin.kopitime-dashboard')
        ->assertSet('tab', 'operasional');
});

it('membaca tab menus dari query string', function () {
    Livewire::withQueryParams(['tab' => 'menus'])
        ->test('admin.kopitime-dashboard')
        ->assertSet('tab', 'menus');
});

it('Live MAE dan Rata-rata Waktu Racik mengecualikan order is_outlier = true', function () {
    makeDashOrder([
        'queue_number' => 'A-001',
        'predicted_prep_min' => 10.0,
        'actual_prep_min' => 12.0,
        'status' => OrderStatus::Completed,
        'is_outlier' => false,
    ]);

    makeDashOrder([
        'queue_number' => 'A-002',
        'predicted_prep_min' => 10.0,
        'actual_prep_min' => 8.0,
        'status' => OrderStatus::Completed,
        'is_outlier' => false,
    ]);

    // Outlier — harus dikecualikan
    makeDashOrder([
        'queue_number' => 'A-003',
        'predicted_prep_min' => 10.0,
        'actual_prep_min' => 70.0,
        'status' => OrderStatus::Completed,
        'is_outlier' => true,
    ]);

    $component = Livewire::test('admin.kopitime-dashboard');
    $ml = $component->get('operationalMlKpis');

    expect($ml['live_mae'])->toBe(2.0);
    expect($ml['avg_actual'])->toBe(10.0);
    expect($ml['outlier_count'])->toBe(1);
    expect($ml['sample_size'])->toBe(2);
});

it('Omzet dan Total Transaksi TETAP menghitung order outlier', function () {
    makeDashOrder([
        'queue_number' => 'A-001',
        'total_amount' => 50000,
        'status' => OrderStatus::Completed,
        'is_outlier' => false,
    ]);

    makeDashOrder([
        'queue_number' => 'A-002',
        'total_amount' => 30000,
        'status' => OrderStatus::Completed,
        'is_outlier' => true,
    ]);

    $component = Livewire::test('admin.kopitime-dashboard');
    $fin = $component->get('financialKpis');

    expect($fin['revenue'])->toBe(80000);
    expect($fin['tx_count'])->toBe(2);
});

it('dataset Chart.js perbandingan mengecualikan outlier dan hanya 15 order terbaru', function () {
    for ($i = 1; $i <= 20; $i++) {
        makeDashOrder([
            'queue_number' => 'N-' . str_pad((string) $i, 3, '0', STR_PAD_LEFT),
            'predicted_prep_min' => 10.0,
            'actual_prep_min' => 11.0,
            'status' => OrderStatus::Completed,
            'is_outlier' => false,
        ]);
    }

    for ($i = 1; $i <= 5; $i++) {
        makeDashOrder([
            'queue_number' => 'O-' . str_pad((string) $i, 3, '0', STR_PAD_LEFT),
            'predicted_prep_min' => 10.0,
            'actual_prep_min' => 70.0,
            'status' => OrderStatus::Completed,
            'is_outlier' => true,
        ]);
    }

    $component = Livewire::test('admin.kopitime-dashboard');
    $payload = $component->get('chartPayload');

    expect($payload['labels'])->toHaveCount(15);
    expect(collect($payload['labels'])->filter(fn ($l) => str_starts_with($l, 'O-'))->count())->toBe(0);
});

it('hourlySalesPayload mengembalikan 14 slot (08:00–21:00)', function () {
    makeDashOrder([
        'total_cups' => 3,
        'started_at' => Carbon::parse('2026-12-26 12:30:00', 'Asia/Jakarta'),
    ]);

    $component = Livewire::test('admin.kopitime-dashboard');
    $hourly = $component->get('hourlySalesPayload');

    expect($hourly['labels'])->toHaveCount(14)
        ->and($hourly['labels'][0])->toBe('08:00')
        ->and($hourly['labels'][13])->toBe('21:00');

    // Jam 12:00 harus berisi 3 cup
    $idx = array_search('12:00', $hourly['labels'], true);
    expect($hourly['data'][$idx])->toBe(3);
});

it('mengubah weather via UpdateShiftSettingsAction menyimpan ke ShiftSetting', function () {
    $component = Livewire::test('admin.kopitime-dashboard')
        ->call('updateWeather', 'Rainy');

    expect(ShiftSetting::current()->weather)->toBe('Rainy');
    $component->assertSet('shiftSetting.weather', 'Rainy');
});

it('mengubah active_baristas via increment/decrement', function () {
    $component = Livewire::test('admin.kopitime-dashboard');
    $initial = ShiftSetting::current()->active_baristas;

    $component->call('incrementBaristas');
    expect(ShiftSetting::current()->active_baristas)->toBe($initial + 1);

    $component->call('decrementBaristas');
    expect(ShiftSetting::current()->active_baristas)->toBe($initial);

    // Tidak boleh turun di bawah 1
    $component->call('decrementBaristas');
    $component->call('decrementBaristas');
    expect(ShiftSetting::current()->active_baristas)->toBe(1);
});

it('mengubah queue_mode via UpdateShiftSettingsAction', function () {
    Livewire::test('admin.kopitime-dashboard')
        ->call('updateQueueMode', 'pager');

    expect(ShiftSetting::current()->queue_mode)->toBe('pager');
});

it('toggle menu mengubah is_available di database', function () {
    $menu = Menu::create([
        'name' => 'Es Kopi Susu',
        'category' => 'Kopi',
        'price' => 18000,
        'is_available' => true,
    ]);

    $component = Livewire::test('admin.kopitime-dashboard')
        ->call('toggleMenuAvailability', $menu->id);

    expect($menu->fresh()->is_available)->toBeFalse();

    $component->call('toggleMenuAvailability', $menu->id);
    expect($menu->fresh()->is_available)->toBeTrue();
});

it('tambah menu baru via modal Livewire', function () {
    Livewire::test('admin.kopitime-dashboard')
        ->call('openCreateMenuModal')
        ->assertSet('showMenuModal', true)
        ->assertSet('editingMenuId', null)
        ->set('menuName', 'Coklat Panas Spesial')
        ->set('menuCategory', 'Non-Kopi')
        ->set('menuPrice', 25000)
        ->set('menuAvailable', true)
        ->call('saveMenu')
        ->assertSet('showMenuModal', false)
        ->assertSet('editingMenuId', null);

    $menu = Menu::where('name', 'Coklat Panas Spesial')->first();
    expect($menu)->not->toBeNull()
        ->and($menu->category)->toBe('Non-Kopi')
        ->and($menu->price)->toBe(25000)
        ->and($menu->is_available)->toBeTrue();
});

it('edit menu via modal Livewire mengubah data di database', function () {
    $menu = Menu::create([
        'name' => 'Matcha Latte',
        'category' => 'Non-Kopi',
        'price' => 23000,
        'is_available' => true,
    ]);

    Livewire::test('admin.kopitime-dashboard')
        ->call('openEditMenuModal', $menu->id)
        ->assertSet('showMenuModal', true)
        ->assertSet('editingMenuId', $menu->id)
        ->assertSet('menuName', 'Matcha Latte')
        ->assertSet('menuCategory', 'Non-Kopi')
        ->assertSet('menuPrice', 23000)
        ->set('menuName', 'Matcha Premium')
        ->set('menuPrice', 28000)
        ->set('menuAvailable', false)
        ->call('saveMenu')
        ->assertSet('showMenuModal', false);

    $menu->refresh();
    expect($menu->name)->toBe('Matcha Premium')
        ->and($menu->price)->toBe(28000)
        ->and($menu->is_available)->toBeFalse();
});

it('validasi saveMenu menolak nama duplikat', function () {
    Menu::create([
        'name' => 'Es Kopi Susu',
        'category' => 'Kopi',
        'price' => 18000,
        'is_available' => true,
    ]);

    Livewire::test('admin.kopitime-dashboard')
        ->call('openCreateMenuModal')
        ->set('menuName', 'Es Kopi Susu')
        ->set('menuCategory', 'Kopi')
        ->set('menuPrice', 18000)
        ->call('saveMenu')
        ->assertHasErrors(['menuName' => 'unique'])
        ->assertSet('showMenuModal', true);

    expect(Menu::where('name', 'Es Kopi Susu')->count())->toBe(1);
});

it('validasi saveMenu menolak harga di bawah 1000', function () {
    Livewire::test('admin.kopitime-dashboard')
        ->call('openCreateMenuModal')
        ->set('menuName', 'Menu Murah')
        ->set('menuCategory', 'Snack')
        ->set('menuPrice', 500)
        ->call('saveMenu')
        ->assertHasErrors(['menuPrice' => 'min']);
});

it('validasi saveMenu menolak kategori invalid', function () {
    Livewire::test('admin.kopitime-dashboard')
        ->call('openCreateMenuModal')
        ->set('menuName', 'Menu Invalid')
        ->set('menuCategory', 'Coffee')
        ->set('menuPrice', 18000)
        ->call('saveMenu')
        ->assertHasErrors(['menuCategory' => 'in']);
});

it('mengarahkan ke /login jika belum login', function () {
    auth()->logout();

    $this->get('/admin/kopitime')
        ->assertRedirect('/login');
});

it('login berhasil dengan kredensial valid', function () {
    $user = \App\Models\User::create([
        'email' => 'admin@kopitime.local',
        'name' => 'Admin KopiTime',
        'password' => \Illuminate\Support\Facades\Hash::make('password'),
    ]);

    Livewire::test('admin.login')
        ->set('email', 'admin@kopitime.local')
        ->set('password', 'password')
        ->call('login')
        ->assertRedirect(route('admin.kopitime'));

    $this->assertAuthenticatedAs($user);
});

it('login gagal dengan password salah', function () {
    \App\Models\User::create([
        'email' => 'admin@kopitime.local',
        'name' => 'Admin KopiTime',
        'password' => \Illuminate\Support\Facades\Hash::make('password'),
    ]);

    Livewire::test('admin.login')
        ->set('email', 'admin@kopitime.local')
        ->set('password', 'salah')
        ->call('login')
        ->assertSet('error', 'Kredensial tidak valid.');

    $this->assertGuest();
});

it('logout mengakhiri sesi dan mengarahkan ke /login', function () {
    $user = \App\Models\User::firstOrCreate(
        ['email' => 'admin@kopitime.local'],
        ['name' => 'Admin KopiTime', 'password' => \Illuminate\Support\Facades\Hash::make('password')]
    );

    $this->actingAs($user);

    Livewire::test('admin.kopitime-dashboard')
        ->call('logout')
        ->assertRedirect(route('login'));

    $this->assertGuest();
});

it('channelPrepTime mengecualikan order is_outlier = true', function () {
    makeDashOrder([
        'queue_number' => 'A-001',
        'order_channel' => OrderChannel::DineIn,
        'actual_prep_min' => 8.0,
        'status' => OrderStatus::Completed,
        'is_outlier' => false,
    ]);

    makeDashOrder([
        'queue_number' => 'A-002',
        'order_channel' => OrderChannel::DineIn,
        'actual_prep_min' => 12.0,
        'status' => OrderStatus::Completed,
        'is_outlier' => false,
    ]);

    makeDashOrder([
        'queue_number' => 'A-003',
        'order_channel' => OrderChannel::DineIn,
        'actual_prep_min' => 70.0,
        'status' => OrderStatus::Completed,
        'is_outlier' => true,
    ]);

    makeDashOrder([
        'queue_number' => 'A-004',
        'order_channel' => OrderChannel::Takeaway,
        'actual_prep_min' => 5.0,
        'status' => OrderStatus::Completed,
        'is_outlier' => false,
    ]);

    $component = Livewire::test('admin.kopitime-dashboard');
    $channels = collect($component->get('channelPrepTime'));

    $dineIn = $channels->firstWhere('label', 'Dine-in');
    $takeaway = $channels->firstWhere('label', 'Takeaway');
    $ojol = $channels->firstWhere('label', 'Grup / Ojol');

    expect($dineIn['avg_min'])->toBe(10.0)
        ->and($dineIn['count'])->toBe(2);

    expect($takeaway['avg_min'])->toBe(5.0)
        ->and($takeaway['count'])->toBe(1);

    expect($ojol['avg_min'])->toBe(0.0)
        ->and($ojol['count'])->toBe(0);
});