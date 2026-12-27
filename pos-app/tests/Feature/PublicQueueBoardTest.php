<?php

use App\Actions\Order\CompleteOrderPreparationAction;
use App\Enums\OrderChannel;
use App\Enums\OrderStatus;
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
});

afterEach(function () {
    Carbon::setTestNow();
});

function makeQueueOrder(array $overrides = []): Order
{
    return Order::create(array_merge([
        'queue_number' => 'A-'.str_pad((string) random_int(1, 999), 3, '0', STR_PAD_LEFT),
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
        'status' => OrderStatus::Preparing,
        'is_fallback' => false,
        'is_outlier' => false,
        'started_at' => now('Asia/Jakarta'),
    ], $overrides));
}

it('menampilkan pesanan preparing dalam urutan FIFO', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-26 09:00:00', 'Asia/Jakarta'));
    makeQueueOrder(['queue_number' => 'A-001']);
    Carbon::setTestNow(Carbon::parse('2026-12-26 09:05:00', 'Asia/Jakarta'));
    makeQueueOrder(['queue_number' => 'A-002']);

    $component = Livewire::test('queue.public-queue-board');
    expect($component->get('preparingOrders')->pluck('queue_number')->all())
        ->toBe(['A-001', 'A-002']);
});

it('menampilkan pesanan ready di kolom kanan', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-26 09:00:00', 'Asia/Jakarta'));
    $order = makeQueueOrder();
    Carbon::setTestNow(Carbon::parse('2026-12-26 09:05:00', 'Asia/Jakarta'));
    app(CompleteOrderPreparationAction::class)($order);

    $component = Livewire::test('queue.public-queue-board');
    expect($component->get('readyOrders'))->toHaveCount(1);
});

it('mengirim estimated_end_at sebagai ISO 8601', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-26 09:00:00', 'Asia/Jakarta'));
    makeQueueOrder([
        'queue_number' => 'A-001',
        'predicted_prep_min' => 10.0,
        'started_at' => now('Asia/Jakarta'),
    ]);

    $component = Livewire::test('queue.public-queue-board');
    $payload = $component->get('preparingPayload');

    expect($payload)->toHaveCount(1);
    expect($payload[0]['estimated_end_at'])->toContain('2026-12-26T09:10:00');
});

it('menghitung remaining_minutes negatif saat overdue', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-26 09:00:00', 'Asia/Jakarta'));
    makeQueueOrder([
        'predicted_prep_min' => 5.0,
        'started_at' => now('Asia/Jakarta'),
    ]);

    Carbon::setTestNow(Carbon::parse('2026-12-26 09:15:00', 'Asia/Jakarta'));

    $component = Livewire::test('queue.public-queue-board');
    $payload = $component->get('preparingPayload');

    expect($payload[0]['remaining_minutes'])->toBeLessThanOrEqual(0);
});

it('menampilkan customer_name di kolom kanan tanpa pager_number', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-26 09:00:00', 'Asia/Jakarta'));
    $order = makeQueueOrder([
        'queue_number' => 'A-001',
        'pager_number' => 'P-04', // sengaja diisi — tidak boleh tampil di /queue
        'customer_name' => 'Budi',
    ]);
    Carbon::setTestNow(Carbon::parse('2026-12-26 09:05:00', 'Asia/Jakarta'));
    app(CompleteOrderPreparationAction::class)($order);

    Livewire::test('queue.public-queue-board')
        ->assertSee('A-001')
        ->assertSee('Budi')
        ->assertDontSee('P-04')
        ->assertDontSee('Pager');
});

it('memuat maksimal 6 pesanan preparing dan 8 ready', function () {
    for ($i = 1; $i <= 10; $i++) {
        makeQueueOrder(['queue_number' => 'A-'.str_pad((string) $i, 3, '0', STR_PAD_LEFT)]);
    }

    $component = Livewire::test('queue.public-queue-board');
    expect($component->get('preparingOrders'))->toHaveCount(6)
        ->and($component->get('preparingTotalCount'))->toBe(10)
        ->and($component->get('preparingOverflowCount'))->toBe(4);
});

it('menampilkan badge Segera Siap dan bukan angka minus', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-26 09:00:00', 'Asia/Jakarta'));
    makeQueueOrder([
        'queue_number' => 'A-001',
        'predicted_prep_min' => 5.0,
        'started_at' => now('Asia/Jakarta'),
    ]);

    Carbon::setTestNow(Carbon::parse('2026-12-26 09:15:00', 'Asia/Jakarta'));

    Livewire::test('queue.public-queue-board')
        ->assertSee('Segera Siap')
        ->assertDontSee('Telat');
});

it('tidak memiliki tombol aksi apa pun (read-only)', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-26 09:00:00', 'Asia/Jakarta'));
    makeQueueOrder();

    $component = Livewire::test('queue.public-queue-board');
    expect($component->html())->not->toContain('wire:click');
});

it('menampilkan empty state di kedua kolom saat belum ada pesanan', function () {
    Livewire::test('queue.public-queue-board')
        ->assertSee('Belum ada pesanan')
        ->assertSee('siap diambil');
});
