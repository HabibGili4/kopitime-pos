<?php

use App\Actions\Order\CompleteOrderPreparationAction;
use App\Actions\Order\MarkOrderPickedUpAction;
use App\Actions\Shift\UpdateShiftSettingsAction;
use App\Enums\OrderChannel;
use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\ShiftSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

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
 * Helper: bikin Order mentah berstatus `preparing` tanpa memanggil Action apa pun.
 * Menggunakan counter statis agar queue_number deterministik dan bebas tabrakan.
 */
function makePreparingOrder(array $overrides = []): Order
{
    static $sequence = 0;
    $sequence++;

    return Order::create(array_merge([
        'queue_number' => 'A-'.str_pad((string) $sequence, 3, '0', STR_PAD_LEFT),
        'customer_name' => 'Tester',
        'pager_number' => 'P-01',
        'order_channel' => OrderChannel::DineIn,
        'traffic_level' => 'Low',
        'time_of_day' => 'Morning',
        'weather' => 'Clear',
        'total_cups' => 1,
        'total_amount' => 18000,
        'payment_method' => 'cash',
        'predicted_prep_min' => 10.0,
        'status' => OrderStatus::Preparing,
        'is_fallback' => false,
        'is_outlier' => false,
        'started_at' => now('Asia/Jakarta'),
    ], $overrides));
}

it('mengisi actual_prep_min dengan 1 desimal dan mengubah status ke ready', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-26 09:00:00', 'Asia/Jakarta'));
    $order = makePreparingOrder(['started_at' => now('Asia/Jakarta')]);

    // 12.4 menit kemudian (744 detik) → harus dibulatkan ke 12.4
    Carbon::setTestNow(Carbon::parse('2026-12-26 09:12:24', 'Asia/Jakarta'));

    $result = app(CompleteOrderPreparationAction::class)($order);

    expect($result->status)->toBe(OrderStatus::Ready)
        ->and((float) $result->actual_prep_min)->toBe(12.4)
        ->and($result->is_outlier)->toBeFalse()
        ->and($result->completed_at)->not->toBeNull();
});

it('idempoten: panggilan kedua saat order sudah ready tidak mengubah data', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-26 09:00:00', 'Asia/Jakarta'));
    $order = makePreparingOrder();

    Carbon::setTestNow(Carbon::parse('2026-12-26 09:10:00', 'Asia/Jakarta'));
    $ready = app(CompleteOrderPreparationAction::class)($order);
    $snapshot = $ready->only(['status', 'actual_prep_min', 'completed_at', 'is_outlier']);

    // 30 menit kemudian, panggil lagi — harus no-op.
    Carbon::setTestNow(Carbon::parse('2026-12-26 09:40:00', 'Asia/Jakarta'));
    $again = app(CompleteOrderPreparationAction::class)($ready);

    expect($again->only(['status', 'actual_prep_min', 'completed_at', 'is_outlier']))
        ->toEqual($snapshot);
});

it('tidak memundurkan status order yang sudah completed kembali ke ready', function () {
    $order = makePreparingOrder(['status' => OrderStatus::Completed]);

    $result = app(CompleteOrderPreparationAction::class)($order);

    expect($result->status)->toBe(OrderStatus::Completed)
        ->and(Order::find($order->id)->status)->toBe(OrderStatus::Completed);
});

it('batas tepat 60 menit tidak dianggap outlier', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-26 09:00:00', 'Asia/Jakarta'));
    $order = makePreparingOrder();

    // Tepat 60.0 menit → harus false (> 60, bukan >= 60)
    Carbon::setTestNow(Carbon::parse('2026-12-26 10:00:00', 'Asia/Jakarta'));

    $result = app(CompleteOrderPreparationAction::class)($order);

    expect($result->status)->toBe(OrderStatus::Ready)
        ->and((float) $result->actual_prep_min)->toBe(60.0)
        ->and($result->is_outlier)->toBeFalse();
});

it('menandai is_outlier = true saat durasi aktual > 60 menit', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-26 09:00:00', 'Asia/Jakarta'));
    $order = makePreparingOrder();

    // 65 menit kemudian
    Carbon::setTestNow(Carbon::parse('2026-12-26 10:05:00', 'Asia/Jakarta'));

    $result = app(CompleteOrderPreparationAction::class)($order);

    expect($result->status)->toBe(OrderStatus::Ready)
        ->and((float) $result->actual_prep_min)->toBe(65.0)
        ->and($result->is_outlier)->toBeTrue();
});

it('menandai is_outlier = true saat forceOutlier = true (durasi 25 menit)', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-26 09:00:00', 'Asia/Jakarta'));
    $order = makePreparingOrder();

    // 25 menit kemudian — di bawah 60, tapi dipaksa outlier
    Carbon::setTestNow(Carbon::parse('2026-12-26 09:25:00', 'Asia/Jakarta'));

    $result = app(CompleteOrderPreparationAction::class)($order, forceOutlier: true);

    expect($result->status)->toBe(OrderStatus::Ready)
        ->and((float) $result->actual_prep_min)->toBe(25.0)
        ->and($result->is_outlier)->toBeTrue();
});

it('MarkOrderPickedUpAction menolak order yang belum ready', function () {
    $order = makePreparingOrder(); // masih preparing

    $result = app(MarkOrderPickedUpAction::class)($order);

    expect($result->status)->toBe(OrderStatus::Preparing)
        ->and(Order::find($order->id)->status)->toBe(OrderStatus::Preparing);
});

it('MarkOrderPickedUpAction meloloskan order ready ke completed', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-26 09:00:00', 'Asia/Jakarta'));
    $order = makePreparingOrder();

    Carbon::setTestNow(Carbon::parse('2026-12-26 09:10:00', 'Asia/Jakarta'));
    $ready = app(CompleteOrderPreparationAction::class)($order);

    $completed = app(MarkOrderPickedUpAction::class)($ready);

    expect($completed->status)->toBe(OrderStatus::Completed);
});

it('UpdateShiftSettingsAction memperbarui weather, active_baristas, dan queue_mode', function () {
    $setting = ShiftSetting::current();

    $updated = app(UpdateShiftSettingsAction::class)(
        weather: 'Rainy',
        activeBaristas: 3,
        queueMode: 'pager',
    );

    expect($updated->weather)->toBe('Rainy')
        ->and($updated->active_baristas)->toBe(3)
        ->and($updated->queue_mode)->toBe('pager')
        ->and($updated->id)->toBe($setting->id);
});

it('UpdateShiftSettingsAction mendukung pembaruan parsial tanpa menimpa kolom lain', function () {
    app(UpdateShiftSettingsAction::class)(
        weather: 'Rainy',
        activeBaristas: 4,
        queueMode: 'pager',
    );

    // Hanya ubah activeBaristas; weather dan queueMode harus tetap.
    $updated = app(UpdateShiftSettingsAction::class)(activeBaristas: 2);

    expect($updated->weather)->toBe('Rainy')
        ->and($updated->active_baristas)->toBe(2)
        ->and($updated->queue_mode)->toBe('pager');
});

it('UpdateShiftSettingsAction melempar ValidationException untuk input invalid', function () {
    $action = app(UpdateShiftSettingsAction::class);

    expect(fn () => $action(activeBaristas: 0))
        ->toThrow(ValidationException::class, 'Jumlah barista aktif minimal 1.');

    expect(fn () => $action(weather: 'Stormy'))
        ->toThrow(ValidationException::class, 'Cuaca harus "Clear" atau "Rainy".');

    expect(fn () => $action(queueMode: 'multi'))
        ->toThrow(ValidationException::class, 'Mode antrean harus "display" atau "pager".');

    // Pastikan tidak ada perubahan yang terjadi pada singleton.
    $setting = ShiftSetting::current();
    expect($setting->weather)->toBe('Clear')
        ->and($setting->active_baristas)->toBe(1)
        ->and($setting->queue_mode)->toBe('display');
});
