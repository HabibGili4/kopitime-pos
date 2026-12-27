<?php

use App\Actions\Order\CompleteOrderPreparationAction;
use App\Actions\Order\CreatePosOrderAction;
use App\Actions\Order\MarkOrderPickedUpAction;
use App\Actions\Shift\SyncWeatherAction;
use App\Enums\OrderChannel;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Models\Menu;
use App\Models\Order;
use App\Models\ShiftSetting;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\On;
use Livewire\Component;

new #[Layout('components.layouts.app')] class extends Component
{
    /** @var array<int, array{id:int, category:string, name:string, price:int, inStock:bool}> */
    public array $menus = [];

    /** @var array<string, mixed> */
    public array $shiftSetting = [];

    public int $activeOrdersCount = 0;

    /** @var array<int, array<string, mixed>> */
    public array $activeOrders = [];

    public bool $showQueueDrawer = false;

    /** Last completed order payload for the success modal + thermal receipt. */
    public ?array $lastOrder = null;

    public bool $showSuccessModal = false;

    public ?string $checkoutError = null;

    public function mount(SyncWeatherAction $syncWeather): void
    {
        try {
            $syncWeather();
        } catch (\Throwable $e) {
            // Weather sync must never block POS boot.
        }

        $this->loadMenus();
        $this->loadShiftSetting();
        $this->loadActiveOrdersCount();
    }

    protected function loadMenus(): void
    {
        $this->menus = Menu::query()
            ->orderBy('id')
            ->get(['id', 'name', 'category', 'price', 'is_available'])
            ->map(fn (Menu $m) => [
                'id' => $m->id,
                'name' => $m->name,
                'category' => $m->category,
                'price' => (int) $m->price,
                'inStock' => (bool) $m->is_available,
            ])
            ->all();
    }

    protected function loadShiftSetting(): void
    {
        $shift = ShiftSetting::current();

        $this->shiftSetting = [
            'weather' => $shift->weather,
            'active_baristas' => (int) $shift->active_baristas,
            'queue_mode' => $shift->queue_mode,
        ];
    }

    protected function loadActiveOrdersCount(): void
    {
        $this->activeOrdersCount = Order::query()
            ->whereIn('status', [OrderStatus::Preparing, OrderStatus::Ready])
            ->count();
    }

    /**
     * Checkout. Invoked ONCE from Alpine when the cashier confirms payment.
     *
     * @param  array<int, array{menu_id:int, quantity:int, notes:?string}>  $items
     */
    public function checkout(
        array $items,
        string $orderChannel,
        string $paymentMethod,
        ?string $customerName = null,
        ?string $pagerNumber = null,
        int $cashPaid = 0,
        bool $autoPrint = true,
    ): void {
        $this->checkoutError = null;

        $paymentMethodEnum = PaymentMethod::tryFrom($paymentMethod);

        if ($paymentMethodEnum === PaymentMethod::Cash) {
            $menuPrices = Menu::whereIn('id', collect($items)->pluck('menu_id')->unique())
                ->pluck('price', 'id');

            $expectedTotal = collect($items)->sum(
                fn (array $item) => ($menuPrices[$item['menu_id'] ?? 0] ?? 0) * max(0, (int) ($item['quantity'] ?? 0))
            );

            if ($cashPaid < $expectedTotal) {
                $this->checkoutError = 'Nominal uang tunai kurang dari total tagihan.';

                return;
            }
        }

        $payload = [
            'items' => $items,
            'order_channel' => $orderChannel,
            'payment_method' => $paymentMethod,
            'customer_name' => $customerName !== '' ? $customerName : null,
            'pager_number' => $pagerNumber !== '' ? $pagerNumber : null,
        ];

        try {
            /** @var Order $order */
            $order = app(CreatePosOrderAction::class)($payload);
        } catch (ValidationException $e) {
            $this->checkoutError = collect($e->errors())->flatten()->first()
                ?? 'Terjadi kesalahan validasi. Periksa kembali pesanan.';

            return;
        }

        $order->loadMissing('items.menu');

        $totalAmount = (int) $order->total_amount;
        $paid = $paymentMethodEnum === PaymentMethod::Cash ? max($cashPaid, $totalAmount) : $totalAmount;

        $this->lastOrder = [
            'queue_number' => $order->queue_number,
            'pager_number' => $order->pager_number,
            'customer_name' => $order->customer_name,
            'order_channel' => $order->order_channel instanceof OrderChannel
                ? $order->order_channel->value
                : (string) $order->order_channel,
            'order_channel_label' => $order->order_channel instanceof OrderChannel
                ? $order->order_channel->label()
                : (string) $order->order_channel,
            'payment_method' => $order->payment_method instanceof PaymentMethod
                ? $order->payment_method->value
                : (string) $order->payment_method,
            'payment_method_label' => $order->payment_method instanceof PaymentMethod
                ? $order->payment_method->label()
                : (string) $order->payment_method,
            'total_cups' => (int) $order->total_cups,
            'total_amount' => $totalAmount,
            'predicted_prep_min' => (float) $order->predicted_prep_min,
            'is_fallback' => (bool) $order->is_fallback,
            'paid' => $paid,
            'change' => max(0, $paid - $totalAmount),
            'date_time' => now()->format('d/m/Y H:i') . ' WIB',
            'time_only' => now()->format('H:i'),
            'target_time' => now()->addMinutes((int) round((float) $order->predicted_prep_min))->format('H:i'),
            'items' => $order->items->map(fn ($item) => [
                'id' => $item->id,
                'name' => $item->menu?->name ?? 'Menu',
                'price' => (int) ($item->menu?->price ?? $item->unit_price ?? 0),
                'qty' => (int) $item->quantity,
                'note' => (string) ($item->notes ?? ''),
            ])->all(),
            'auto_print' => $autoPrint,
        ];

        $this->showSuccessModal = true;
        $this->loadActiveOrdersCount();
    }

    public function closeSuccessModal(): void
    {
        $this->showSuccessModal = false;
        $this->lastOrder = null;
        $this->checkoutError = null;
    }

    public function refreshQueueCount(): void
    {
        $this->loadActiveOrdersCount();
    }

    public function openQueueDrawer(): void
    {
        $this->showQueueDrawer = true;
        $this->loadActiveOrders();
    }

    public function closeQueueDrawer(): void
    {
        $this->showQueueDrawer = false;
    }

    public function loadActiveOrders(): void
    {
        $orders = Order::with('items.menu')
            ->whereIn('status', [OrderStatus::Preparing, OrderStatus::Ready])
            ->orderBy('started_at')
            ->limit(20)
            ->get();

        $this->activeOrders = $orders->map(function (Order $order) {
            $channelLabel = $order->order_channel instanceof OrderChannel
                ? $order->order_channel->label()
                : (string) $order->order_channel;

            $status = $order->status instanceof OrderStatus
                ? $order->status->value
                : (string) $order->status;

            $startedAt = $order->started_at;
            $predicted = (float) $order->predicted_prep_min;
            $endedAt = $startedAt->copy()->addMinutes((int) round($predicted));
            $remaining = (int) now('Asia/Jakarta')->diffInMinutes($endedAt, false);

            return [
                'id' => $order->id,
                'queue_number' => $order->queue_number,
                'pager_number' => $order->pager_number,
                'customer_name' => $order->customer_name,
                'order_channel' => $channelLabel,
                'status' => $status,
                'predicted_prep_min' => $predicted,
                'started_at_iso' => $startedAt->toIso8601String(),
                'remaining_minutes' => $remaining,
                'total_cups' => (int) $order->total_cups,
                'items' => $order->items->map(fn ($item) => [
                    'id' => $item->id,
                    'name' => $item->menu?->name ?? 'Menu',
                    'qty' => (int) $item->quantity,
                    'note' => (string) ($item->notes ?? ''),
                ])->all(),
            ];
        })->all();

        $this->activeOrdersCount = count($this->activeOrders);
    }

    public function completePreparation(int $orderId): void
    {
        app(CompleteOrderPreparationAction::class)(Order::findOrFail($orderId));

        $this->loadActiveOrders();
    }

    public function markPickedUp(int $orderId): void
    {
        app(MarkOrderPickedUpAction::class)(Order::findOrFail($orderId));

        $this->loadActiveOrders();
    }

    public function formatRupiah(int $value): string
    {
        return 'Rp ' . number_format($value, 0, ',', '.');
    }

    public function render()
    {
        return view('livewire.pos.cashier-terminal');
    }
};
?>

<div
    x-data="posCashier(@js([
        'menus' => $menus,
        'shiftSetting' => $shiftSetting,
        'activeOrdersCount' => $activeOrdersCount,
        'activeOrders' => $activeOrders,
        'showQueueDrawer' => $showQueueDrawer,
        'lastOrder' => $lastOrder,
        'showSuccessModal' => $showSuccessModal,
        'checkoutError' => $checkoutError,
        'paymentMethods' => array_map(
            fn (\App\Enums\PaymentMethod $method) => ['value' => $method->value, 'label' => $method->label()],
            \App\Enums\PaymentMethod::cases(),
        ),
        'cashMethodValue' => \App\Enums\PaymentMethod::Cash->value,
    ]))"
    x-init="syncFromServer()"
    @checkout-succeeded.window="onCheckoutSucceeded($event.detail)"
    @checkout-failed.window="onCheckoutFailed($event.detail)"
    @keydown.enter.window="if (showSuccessModal) { startNewTransaction(); }"
    @keydown.escape.window="if (showPaymentModal) { showPaymentModal = false; } else if (showQueueDrawer) { closeQueueDrawer(); } else if (showNoteModal) { showNoteModal = false; }"
    class="h-screen overflow-hidden flex flex-col"
>
    {{-- ═══════════════════════════════════════════════════════════════
         TOPBAR (56px) — non-technical operational header
         ═══════════════════════════════════════════════════════════════ --}}
    <header class="h-[56px] shrink-0 px-6 bg-light-surface-container-lowest border-b border-light-outline-variant flex items-center justify-between gap-4">
        <div class="flex items-center gap-2">
            <div class="w-8 h-8 rounded-lg bg-light-primary text-light-on-primary flex items-center justify-center">
                <span class="material-symbols-outlined text-base" aria-hidden="true">local_cafe</span>
            </div>
            <span class="font-headline text-headline-md text-light-on-surface">KopiTime POS</span>
        </div>

        <div class="flex items-center gap-2">
            <span role="status" class="inline-flex items-center gap-1 px-2 py-1 rounded-full bg-success-container text-on-success-container font-label text-label-sm">
                <span>● Estimasi Waktu: Otomatis</span>
            </span>

            <button
                type="button"
                id="open-queue-drawer"
                @click="openQueueDrawer()"
                class="inline-flex items-center gap-1 px-2 py-1 rounded-full bg-light-surface-container-lowest text-light-on-surface border border-light-outline-variant hover:bg-light-surface-container font-label text-label-sm tabular-nums transition-colors"
            >
                <span class="material-symbols-outlined text-body-md" aria-hidden="true">format_list_bulleted</span>
                <span x-text="'Antrean Aktif: ' + activeOrdersCount + ' ▾'"></span>
            </button>

            <span role="status" class="inline-flex items-center gap-1 px-2 py-1 rounded-full bg-light-surface-container text-light-on-surface-variant border border-light-outline-variant font-label text-label-sm tabular-nums">
                <span x-text="shiftSetting.active_baristas + ' Barista · ' + (shiftSetting.weather === 'Rainy' ? 'Hujan' : 'Cerah')"></span>
            </span>
        </div>
    </header>

    {{-- Split-Screen Workspace: 65% Left Catalog / 35% Right Cart --}}
    <div class="flex-1 min-h-0 grid grid-cols-1 lg:grid-cols-[65fr_35fr]">

        {{-- ═══════════════════════════════════════════════════════════════
             MENU CATALOG
             ═══════════════════════════════════════════════════════════════ --}}
        <section aria-label="Katalog Menu" class="min-h-0 flex flex-col bg-light-background p-6 gap-4">

            <nav aria-label="Kategori Menu" class="shrink-0 flex items-center gap-2 flex-wrap">
                <template x-for="cat in categories" :key="cat">
                    <button
                        type="button"
                        @click="selectedCategory = cat"
                        :class="selectedCategory === cat
                            ? 'min-h-11 px-6 rounded-full bg-cta-emerald text-on-cta font-label text-label-lg transition-colors'
                            : 'min-h-11 px-6 rounded-full bg-light-surface-container-lowest border border-light-outline-variant text-light-on-surface font-label text-label-lg transition-colors hover:bg-light-surface-container-low'"
                    >
                        <span x-text="cat"></span>
                    </button>
                </template>
            </nav>

            <main class="flex-1 min-h-0 overflow-y-auto pr-1">
                <div id="menu-grid" class="grid grid-cols-2 md:grid-cols-3 gap-4 items-stretch">
                    <template x-for="menu in filteredMenus" :key="menu.id">
                        <div
                            role="button"
                            :tabindex="menu.inStock ? 0 : -1"
                            :aria-disabled="!menu.inStock"
                            @click="menu.inStock && addToCart(menu)"
                            @keydown.enter.prevent="menu.inStock && addToCart(menu)"
                            @keydown.space.prevent="menu.inStock && addToCart(menu)"
                            :class="!menu.inStock
                                ? 'relative h-full min-h-[132px] rounded-xl bg-light-surface-container-lowest border border-light-outline-variant p-4 flex flex-col justify-between gap-4 opacity-50 pointer-events-none'
                                : (getCartQty(menu.id) > 0
                                    ? 'relative h-full min-h-[132px] rounded-xl bg-emerald-tint border-2 border-cta-emerald p-4 flex flex-col justify-between gap-4 cursor-pointer transition-colors'
                                    : 'relative h-full min-h-[132px] rounded-xl bg-light-surface-container-lowest border border-light-outline-variant p-4 flex flex-col justify-between gap-4 cursor-pointer transition-colors hover:bg-light-surface-container-low')"
                        >
                            <span
                                x-show="menu.inStock && getCartQty(menu.id) > 0"
                                x-cloak
                                :aria-label="getCartQty(menu.id) + ' item di keranjang'"
                                class="absolute top-3 right-3 w-7 h-7 rounded-full bg-cta-emerald text-on-cta flex items-center justify-center font-label text-label-md tabular-nums"
                                x-text="getCartQty(menu.id)"
                            ></span>

                            <span
                                x-show="!menu.inStock"
                                class="absolute top-3 right-3 px-2 py-1 rounded-full bg-light-error-container text-light-on-error-container font-label text-label-sm"
                            >Habis</span>

                            <div class="flex flex-col gap-1" :class="!menu.inStock ? 'pr-14' : (getCartQty(menu.id) > 0 ? 'pr-8' : '')">
                                <span
                                    class="font-label text-label-sm uppercase tracking-wider"
                                    :class="getCartQty(menu.id) > 0 && menu.inStock ? 'text-cta-emerald' : 'text-muted-stone'"
                                    x-text="menu.category"
                                ></span>
                                <h3 class="font-title text-title-md text-light-on-surface text-balance" x-text="menu.name"></h3>
                            </div>

                            <p class="font-label text-label-lg tabular-nums text-light-on-surface" x-text="formatRupiah(menu.price)"></p>
                        </div>
                    </template>
                </div>
            </main>
        </section>

        {{-- ═══════════════════════════════════════════════════════════════
             CART PANEL
             ═══════════════════════════════════════════════════════════════ --}}
        <aside aria-label="Keranjang" class="min-h-0 bg-light-surface-container-lowest border-l border-light-outline-variant flex flex-col">

            <div class="shrink-0 px-6 py-4 border-b border-light-outline-variant flex items-center justify-between gap-2">
                <div class="flex items-center gap-2">
                    <h2 class="font-headline text-headline-md text-light-on-surface">Keranjang</h2>
                    <span
                        :class="totalItems > 0
                            ? 'px-2 py-1 rounded-full bg-emerald-pill-bg text-emerald-pill-text font-label text-label-sm tabular-nums'
                            : 'px-2 py-1 rounded-full bg-light-surface-container border border-light-outline-variant text-light-on-surface-variant font-label text-label-sm tabular-nums'"
                        x-text="totalItems + ' Cup'"
                    ></span>
                </div>
                <button
                    type="button"
                    :disabled="cart.length === 0"
                    @click="clearCart()"
                    :class="cart.length > 0
                        ? 'px-2 py-1 rounded-lg text-light-on-error-container font-label text-label-md transition-colors hover:bg-light-error-container'
                        : 'px-2 py-1 rounded-lg text-muted-stone font-label text-label-md cursor-not-allowed opacity-70'"
                >Hapus Semua</button>
            </div>

            <div
                x-show="cart.length === 0"
                x-cloak
                class="flex-1 min-h-0 px-6 py-4 flex flex-col items-center justify-center text-center gap-2"
            >
                <div class="w-14 h-14 rounded-2xl bg-light-surface-container border border-light-outline-variant flex items-center justify-center text-muted-stone mb-1">
                    <span class="material-symbols-outlined text-[28px]" aria-hidden="true">local_cafe</span>
                </div>
                <p class="font-title text-title-md text-light-on-surface">Keranjang Masih Kosong</p>
                <p class="font-body text-body-md text-light-on-surface-variant max-w-[240px]">Ketuk menu di sebelah kiri untuk memulai transaksi</p>
            </div>

            <div
                x-show="cart.length > 0"
                x-cloak
                class="flex-1 min-h-0 overflow-y-auto cart-scroll px-6 py-4 flex flex-col gap-4"
            >
                <template x-for="(item, index) in cart" :key="item.id">
                    <div
                        class="flex items-start justify-between gap-2"
                        :class="index < cart.length - 1 ? 'pb-4 border-b border-light-outline-variant' : ''"
                    >
                        <div class="flex flex-col gap-0.5 min-w-0 flex-1">
                            <span class="font-title text-title-md text-light-on-surface" x-text="item.name"></span>
                            <span class="font-body text-mono-sm text-muted-stone tabular-nums" x-text="formatRupiah(item.price)"></span>

                            <button
                                type="button"
                                @click="openNoteEditor(item)"
                                class="inline-flex items-center gap-1.5 mt-1 -ml-1 px-1 py-0.5 rounded-lg text-left text-muted-stone hover:text-light-on-surface hover:bg-light-surface-container transition-colors w-fit min-h-[28px]"
                            >
                                <template x-if="item.note">
                                    <span class="flex items-center gap-1">
                                        <span class="material-symbols-outlined text-label-md" aria-hidden="true">edit</span>
                                        <span class="font-body text-mono-sm italic text-muted-stone" x-text="'Catatan: ' + item.note"></span>
                                    </span>
                                </template>
                                <template x-if="!item.note">
                                    <span class="font-label text-mono-sm">+ Catatan</span>
                                </template>
                            </button>
                        </div>

                        <div class="flex items-center gap-2 shrink-0">
                            <div class="flex items-center gap-1.5">
                                <button
                                    type="button"
                                    @click="decrementQty(item.id)"
                                    :aria-label="'Kurangi ' + item.name"
                                    class="w-10 h-10 rounded-lg bg-light-surface-container border border-light-outline-variant text-light-on-surface flex items-center justify-center font-label text-label-lg transition-colors hover:bg-light-surface-container-high active:scale-95"
                                >−</button>
                                <span class="w-5 text-center font-label text-label-lg tabular-nums text-light-on-surface" x-text="item.qty"></span>
                                <button
                                    type="button"
                                    @click="incrementQty(item.id)"
                                    :aria-label="'Tambah ' + item.name"
                                    class="w-10 h-10 rounded-lg bg-light-surface-container border border-light-outline-variant text-light-on-surface flex items-center justify-center font-label text-label-lg transition-colors hover:bg-light-surface-container-high active:scale-95"
                                >+</button>
                            </div>
                            <span class="w-20 text-right font-label text-label-md tabular-nums text-light-on-surface" x-text="formatRupiah(item.price * item.qty)"></span>
                        </div>
                    </div>
                </template>
            </div>

            {{-- CART FOOTER --}}
            <div class="shrink-0 border-t border-light-outline-variant px-6 py-4 bg-light-surface-container-lowest flex flex-col gap-2">

                <div class="flex flex-col gap-1">
                    <span class="font-label text-label-sm text-light-on-surface-variant">Saluran Pesanan</span>
                    <div class="grid grid-cols-3 gap-1 p-1 rounded-xl bg-light-surface-container" role="group" aria-label="Saluran Pesanan">
                        <template x-for="ch in channels" :key="ch.value">
                            <button
                                type="button"
                                @click="orderChannel = ch.value"
                                :class="orderChannel === ch.value
                                    ? 'py-2 px-1 rounded-lg bg-cta-emerald text-on-cta font-label text-label-md transition-colors'
                                    : 'py-2 px-1 rounded-lg text-light-on-surface-variant font-label text-label-md transition-colors hover:text-light-on-surface'"
                            >
                                <span x-text="ch.label"></span>
                            </button>
                        </template>
                    </div>
                </div>

                <div class="flex items-center justify-between gap-2 pt-1">
                    <span class="font-label text-label-md text-light-on-surface-variant">Total Harga</span>
                    <span class="font-headline text-headline-lg font-bold tabular-nums text-light-on-surface" x-text="formatRupiah(subtotal)"></span>
                </div>

                <button
                    type="button"
                    :disabled="cart.length === 0"
                    @click="openPaymentModal()"
                    :class="cart.length === 0
                        ? 'w-full min-h-[56px] px-4 rounded-xl bg-light-surface-container-high text-light-on-surface-variant font-label text-label-lg tracking-wide cursor-not-allowed'
                        : 'w-full min-h-[56px] px-4 rounded-xl bg-cta-emerald text-on-cta font-label text-label-lg tracking-wide transition-opacity hover:opacity-95 active:scale-[0.99]'"
                >
                    <span x-text="cart.length === 0 ? 'LANJUT BAYAR' : 'LANJUT BAYAR (' + formatRupiah(subtotal) + ')'"></span>
                </button>
            </div>
        </aside>
    </div>

    {{-- ═══════════════════════════════════════════════════════════════════
         MODAL: ITEM NOTE EDITOR
         ═══════════════════════════════════════════════════════════════════ --}}
    <div
        x-show="showNoteModal"
        x-cloak
        role="dialog"
        aria-modal="true"
        class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-6"
        @click.self="showNoteModal = false"
    >
        <div class="w-full max-w-[360px] rounded-2xl bg-light-surface-container-lowest border border-light-outline-variant shadow-xl p-6 flex flex-col gap-4">
            <div class="flex items-center justify-between gap-2">
                <h3 class="font-headline text-title-md text-light-on-surface" x-text="'Catatan: ' + (editingItem ? editingItem.name : '')"></h3>
                <button type="button" @click="showNoteModal = false" class="w-8 h-8 rounded-lg hover:bg-light-surface-container text-light-on-surface">✕</button>
            </div>
            <textarea
                rows="3"
                x-model="editingNoteText"
                placeholder="Contoh: Less sugar, less ice, oat milk..."
                class="w-full rounded-xl border border-light-outline-variant bg-light-surface-container-low px-4 py-2 font-body text-body-md text-light-on-surface focus:border-light-primary focus:ring-1 focus:ring-light-primary"
            ></textarea>
            <div class="flex items-center justify-end gap-2">
                <button type="button" @click="showNoteModal = false" class="px-4 py-2 rounded-xl border border-light-outline-variant text-light-on-surface font-label text-label-md hover:bg-light-surface-container-low">Batal</button>
                <button type="button" @click="saveItemNote()" class="px-4 py-2 rounded-xl bg-light-primary text-light-on-primary font-label text-label-md hover:opacity-95">Simpan Catatan</button>
            </div>
        </div>
    </div>

    {{-- ═══════════════════════════════════════════════════════════════════
         MODAL: PAYMENT (Progressive Disclosure)
         ═══════════════════════════════════════════════════════════════════ --}}
    <div
        x-show="showPaymentModal"
        x-cloak
        x-transition.opacity
        role="dialog"
        aria-modal="true"
        aria-labelledby="payment-modal-title"
        class="fixed inset-0 z-50 flex items-end sm:items-center justify-center bg-black/50 p-0 sm:p-6"
        @click.self="showPaymentModal = false"
    >
        <div class="w-full sm:max-w-[520px] max-h-[92vh] overflow-y-auto rounded-t-3xl sm:rounded-3xl bg-light-surface-container-lowest border border-light-outline-variant shadow-2xl flex flex-col">

            <div class="sticky top-0 z-10 bg-light-surface-container-lowest px-6 py-4 border-b border-light-outline-variant flex items-center justify-between gap-2">
                <h2 id="payment-modal-title" class="font-headline text-headline-md text-light-on-surface">Pembayaran</h2>
                <button
                    type="button"
                    @click="showPaymentModal = false"
                    aria-label="Tutup modal pembayaran"
                    class="shrink-0 w-9 h-9 rounded-lg border border-light-outline-variant bg-light-surface-container-low text-light-on-surface hover:bg-light-surface-container flex items-center justify-center font-label text-label-lg"
                >✕</button>
            </div>

            <div class="px-6 py-4 flex flex-col gap-4">

                {{-- Error banner --}}
                <div
                    x-show="checkoutError"
                    x-cloak
                    role="alert"
                    class="rounded-xl border-2 border-rose-alert-border bg-rose-alert-bg px-4 py-3 text-rose-alert-text font-label text-label-md"
                    x-text="checkoutError"
                ></div>

                <div class="rounded-2xl bg-light-surface-container border border-light-outline-variant p-4 flex flex-col gap-1 items-center text-center">
                    <span class="font-label text-label-sm uppercase tracking-widest text-light-on-surface-variant">Total Tagihan</span>
                    <span class="font-headline text-[48px] font-bold leading-none tracking-tight text-light-on-surface tabular-nums" x-text="formatRupiah(subtotal)"></span>
                    <span class="font-body text-body-md text-light-on-surface-variant tabular-nums" x-text="totalItems + ' Cup · ' + channelLabel()"></span>
                </div>

                {{-- Payment Method --}}
                <div class="flex flex-col gap-1.5">
                    <span class="font-label text-label-sm text-light-on-surface-variant">Metode Bayar</span>
                    <div class="grid grid-cols-3 gap-1 p-1 rounded-xl bg-light-surface-container" role="group" aria-label="Metode Bayar">
                        <template x-for="pm in paymentMethods" :key="pm.value">
                            <button
                                type="button"
                                @click="paymentMethod = pm.value"
                                :class="paymentMethod === pm.value
                                    ? 'py-3 px-1 rounded-lg bg-cta-emerald text-on-cta font-label text-label-md transition-colors'
                                    : 'py-3 px-1 rounded-lg text-light-on-surface-variant font-label text-label-md transition-colors hover:text-light-on-surface'"
                            >
                                <span x-text="pm.label"></span>
                            </button>
                        </template>
                    </div>
                </div>

                {{-- Cash only: quick pills + custom input + change indicator --}}
                <div x-show="paymentMethod === cashMethodValue" class="flex flex-col gap-2">
                    <span class="font-label text-label-sm text-light-on-surface-variant">Uang Diterima</span>

                    <div class="grid grid-cols-4 gap-1">
                        <button
                            type="button"
                            @click="setCashExact()"
                            :class="activeCashPill === 'exact'
                                ? 'min-h-11 px-2 rounded-lg bg-cta-emerald text-on-cta font-label text-label-sm transition-colors'
                                : 'min-h-11 px-2 rounded-lg bg-light-surface-container border border-light-outline-variant text-light-on-surface font-label text-label-sm hover:bg-light-surface-container-high transition-colors'"
                        >Pas</button>
                        <button
                            type="button"
                            @click="setCashPreset(50000)"
                            :class="activeCashPill === 50000
                                ? 'min-h-11 px-2 rounded-lg bg-cta-emerald text-on-cta font-label text-label-sm transition-colors'
                                : 'min-h-11 px-2 rounded-lg bg-light-surface-container border border-light-outline-variant text-light-on-surface font-label text-label-sm hover:bg-light-surface-container-high transition-colors'"
                        >50rb</button>
                        <button
                            type="button"
                            @click="setCashPreset(100000)"
                            :class="activeCashPill === 100000
                                ? 'min-h-11 px-2 rounded-lg bg-cta-emerald text-on-cta font-label text-label-sm transition-colors'
                                : 'min-h-11 px-2 rounded-lg bg-light-surface-container border border-light-outline-variant text-light-on-surface font-label text-label-sm hover:bg-light-surface-container-high transition-colors'"
                        >100rb</button>
                        <label for="custom-cash-input" class="sr-only">Nominal tunai kustom</label>
                        <input
                            id="custom-cash-input"
                            type="text"
                            inputmode="numeric"
                            :value="cashInputDisplay"
                            @input="handleCashInput($event.target.value)"
                            placeholder="Kustom"
                            aria-label="Nominal tunai kustom"
                            class="min-h-11 w-full rounded-lg border border-light-outline-variant bg-light-surface-container-lowest px-2 font-mono text-label-sm text-light-on-surface placeholder:text-muted-stone tabular-nums text-right focus:border-light-primary focus:ring-1 focus:ring-light-primary"
                        >
                    </div>

                    <div
                        :class="cashChange >= 0
                            ? 'bg-emerald-tint border-cta-emerald'
                            : 'bg-rose-alert-bg border-rose-alert-border'"
                        class="rounded-xl border-2 px-4 py-2 flex items-center justify-between gap-2"
                    >
                        <span class="font-label text-label-md text-light-on-surface-variant"
                              x-text="cashChange >= 0 ? 'Kembalian' : 'Kurang'"></span>
                        <span
                            :class="cashChange >= 0 ? 'text-cta-emerald' : 'text-rose-alert-text'"
                            class="font-headline text-headline-lg font-bold tabular-nums"
                            x-text="cashChange >= 0 ? formatRupiah(cashChange) : formatRupiah(Math.abs(cashChange))"
                        ></span>
                    </div>
                </div>

                <div x-show="paymentMethod !== cashMethodValue" class="rounded-xl bg-light-surface-container border border-light-outline-variant px-4 py-2">
                    <p class="font-body text-body-md text-light-on-surface-variant text-center"
                       x-text="'Pembayaran via ' + paymentMethodLabel() + ' — pastikan pembayaran terkonfirmasi di mesin EDC / QR.'"></p>
                </div>

                <div class="flex flex-col gap-2">
                    <div>
                        <label for="customer-name" class="font-label text-label-sm text-light-on-surface-variant block mb-1">Nama Pelanggan (opsional)</label>
                        <input
                            id="customer-name"
                            type="text"
                            x-model="customerName"
                            placeholder="Contoh: Andi"
                            class="w-full rounded-xl border border-light-outline-variant bg-light-surface-container-low px-4 py-2 font-body text-body-md text-light-on-surface placeholder:text-muted-stone focus:border-light-primary focus:ring-1 focus:ring-light-primary"
                        >
                    </div>
                    <div>
                        <label for="pager-number" class="font-label text-label-sm text-light-on-surface-variant block mb-1">No. Pager / Meja</label>
                        <input
                            id="pager-number"
                            type="text"
                            x-model="pagerNumber"
                            :placeholder="pagerPlaceholder()"
                            :class="shiftSetting.queue_mode === 'pager'
                                ? 'w-full rounded-xl border-2 border-amber-accent bg-amber-tint px-4 py-2 font-mono text-body-md text-light-on-surface tabular-nums placeholder:text-on-amber-tint focus:border-amber-accent focus:ring-1 focus:ring-amber-accent'
                                : 'w-full rounded-xl border border-light-outline-variant bg-light-surface-container-low px-4 py-2 font-mono text-body-md text-light-on-surface tabular-nums placeholder:text-muted-stone focus:border-light-primary focus:ring-1 focus:ring-light-primary'"
                        >
                    </div>
                </div>

                <label class="inline-flex items-center gap-2.5 cursor-pointer select-none px-1 py-1">
                    <input type="checkbox" x-model="autoPrint" class="w-5 h-5 rounded border-light-outline-variant text-cta-emerald focus:ring-cta-emerald">
                    <span class="font-label text-label-md text-light-on-surface">Auto-cetak struk &amp; tiket</span>
                </label>
            </div>

            <div class="sticky bottom-0 bg-light-surface-container-lowest px-6 py-4 border-t border-light-outline-variant">
                <button
                    type="button"
                    @click="processCheckout()"
                    :disabled="!canConfirmPayment || isSubmitting"
                    :class="(!canConfirmPayment || isSubmitting)
                        ? 'w-full min-h-[56px] px-4 rounded-xl bg-light-surface-container-high text-light-on-surface-variant font-label text-label-lg tracking-wide cursor-not-allowed'
                        : 'w-full min-h-[56px] px-4 rounded-xl bg-cta-emerald text-on-cta font-label text-label-lg tracking-wide transition-opacity hover:opacity-95 active:scale-[0.99]'"
                >
                    <span x-text="isSubmitting ? 'MEMPROSES...' : 'SELESAIKAN & CETAK STRUK'"></span>
                </button>
            </div>
        </div>
    </div>

    {{-- ═══════════════════════════════════════════════════════════════════
         MODAL: SUCCESS
         ═══════════════════════════════════════════════════════════════════ --}}
    <div
        x-show="showSuccessModal"
        x-cloak
        x-transition.opacity
        role="dialog"
        aria-modal="true"
        aria-labelledby="checkout-confirmation-title"
        class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-6"
    >
        <div class="w-full max-w-[400px] rounded-3xl bg-light-surface-container-lowest border border-light-outline-variant shadow-2xl p-7 flex flex-col items-center text-center gap-4">

            <div class="flex flex-col items-center gap-2">
                <div class="w-14 h-14 rounded-full bg-success-container text-on-success-container flex items-center justify-center">
                    <span class="material-symbols-outlined text-[28px]" style="font-variation-settings: 'FILL' 1;" aria-hidden="true">check_circle</span>
                </div>
                <h2 id="checkout-confirmation-title" class="font-headline text-headline-md text-light-on-surface">Pesanan Masuk Antrean</h2>
            </div>

            <div class="w-full rounded-2xl bg-light-surface-container p-4 flex flex-col items-center gap-1.5">
                <span class="font-label text-label-sm uppercase tracking-widest text-light-on-surface-variant">NOMOR ANTREAN</span>
                <span class="font-headline text-[48px] font-bold leading-none tracking-tight text-light-on-surface tabular-nums py-0.5"
                      x-text="lastOrder ? lastOrder.queue_number : 'A-001'"></span>
                <span x-show="lastOrder && lastOrder.pager_number"
                      class="px-2 py-1 rounded-full bg-amber-tint text-on-amber-tint border border-amber-accent font-label text-label-sm tabular-nums"
                      x-text="'Pager / Meja: ' + (lastOrder ? lastOrder.pager_number : '-')"></span>
            </div>

            <div class="flex flex-col items-center gap-1.5">
                <p class="font-title text-title-md text-light-on-surface tabular-nums"
                   x-text="'Estimasi Waktu Tunggu: ' + (lastOrder ? formatMinutes(lastOrder.predicted_prep_min) : '12') + ' Menit'"></p>
                <span class="inline-flex items-center px-2 py-1 rounded-full bg-success-container text-on-success-container font-label text-label-sm"
                      x-text="lastOrder && lastOrder.is_fallback ? '• Estimasi: Standar' : '• Estimasi Waktu: Otomatis'"></span>
            </div>

            <div class="w-full flex flex-col items-center gap-2 pt-1 border-t border-light-outline-variant">
                <p class="font-body text-body-md text-light-on-surface-variant tabular-nums pt-2"
                   x-text="lastOrder ? (lastOrder.total_cups + ' Cup · ' + (lastOrder.order_channel_label ?? lastOrder.order_channel) + ' · ' + (lastOrder.payment_method_label ?? lastOrder.payment_method) + ' · ' + formatRupiah(lastOrder.total_amount)) : ''"></p>
                <span x-show="lastOrder && lastOrder.payment_method === cashMethodValue"
                      class="inline-flex items-center px-4 py-1 rounded-full bg-emerald-pill-bg text-emerald-pill-text font-label text-label-md tabular-nums"
                      x-text="'Kembalian Tunai: ' + formatRupiah(lastOrder ? lastOrder.change : 0)"></span>
            </div>

            <div class="w-full flex flex-col gap-2 pt-1">
                <button
                    type="button"
                    @click="startNewTransaction()"
                    class="w-full min-h-12 px-4 rounded-xl bg-light-primary text-light-on-primary font-label text-label-lg hover:opacity-95 transition-opacity"
                >Transaksi Baru (Enter)</button>
                <button
                    type="button"
                    @click="printReceipt()"
                    class="w-full min-h-11 px-4 rounded-xl border border-light-outline-variant bg-light-surface-container-lowest text-light-on-surface hover:bg-light-surface-container-low font-label text-label-md inline-flex items-center justify-center gap-2 transition-colors"
                >
                    <span class="material-symbols-outlined text-title-md" aria-hidden="true">print</span>
                    <span>Cetak Ulang Struk</span>
                </button>
            </div>
        </div>
    </div>

    {{-- ═══════════════════════════════════════════════════════════════════
         SLIDE-OVER QUEUE DRAWER
         ═══════════════════════════════════════════════════════════════════ --}}
    <div
        x-show="showQueueDrawer"
        x-cloak
        x-transition.opacity
        id="queue-drawer-backdrop"
        role="dialog"
        aria-modal="true"
        aria-labelledby="queue-drawer-title"
        class="fixed inset-0 z-50 flex justify-end bg-black/40"
        @click.self="closeQueueDrawer()"
    >
        <aside class="w-[380px] max-w-full h-full bg-light-surface-container-lowest border-l border-light-outline-variant shadow-2xl flex flex-col">

            {{-- Header --}}
            <div class="shrink-0 px-6 py-4 border-b border-light-outline-variant flex items-center justify-between gap-2">
                <div class="flex items-center gap-2 min-w-0">
                    <h2 id="queue-drawer-title" class="font-headline text-title-md font-bold text-light-on-surface">Kelola Antrean Aktif</h2>
                    <span class="shrink-0 px-2 py-1 rounded-full bg-light-surface-container text-light-on-surface-variant border border-light-outline-variant font-label text-label-sm tabular-nums"
                          x-text="activeOrders.length + ' Pesanan'"></span>
                </div>
                <button
                    type="button"
                    id="close-queue-drawer"
                    @click="closeQueueDrawer()"
                    aria-label="Tutup panel antrean"
                    class="shrink-0 w-9 h-9 rounded-lg border border-light-outline-variant bg-light-surface-container-low text-light-on-surface hover:bg-light-surface-container flex items-center justify-center font-label text-label-lg"
                >✕</button>
            </div>

            {{-- Tabs --}}
            <div class="shrink-0 px-6 py-2 border-b border-light-outline-variant grid grid-cols-2 gap-1">
                <button
                    type="button"
                    @click="drawerTab = 'preparing'"
                    :class="drawerTab === 'preparing'
                        ? 'min-h-9 px-2 rounded-full bg-light-primary text-light-on-primary font-label text-label-sm'
                        : 'min-h-9 px-2 rounded-full bg-light-surface-container text-light-on-surface-variant border border-light-outline-variant font-label text-label-sm hover:bg-light-surface-container-high'"
                    x-text="'Sedang Diracik (' + preparingOrders.length + ')'"
                ></button>
                <button
                    type="button"
                    @click="drawerTab = 'ready'"
                    :class="drawerTab === 'ready'
                        ? 'min-h-9 px-2 rounded-full bg-light-primary text-light-on-primary font-label text-label-sm'
                        : 'min-h-9 px-2 rounded-full bg-emerald-pill-bg text-emerald-pill-text border border-emerald-border/40 font-label text-label-sm hover:bg-emerald-tint'"
                    x-text="'Siap Diambil (' + readyOrders.length + ')'"
                ></button>
            </div>

            {{-- Body --}}
            <div class="flex-1 min-h-0 overflow-y-auto px-6 py-4 flex flex-col gap-4">

                {{-- TAB: Sedang Diracik --}}
                <div x-show="drawerTab === 'preparing'" class="flex flex-col gap-4">
                    <template x-if="preparingOrders.length === 0">
                        <p class="text-center font-body text-body-md text-muted-stone py-8">Tidak ada pesanan yang sedang diracik.</p>
                    </template>
                    <template x-for="order in preparingOrders" :key="order.id">
                        <article class="rounded-xl border border-light-outline-variant border-t-4 border-t-kds-warning bg-light-surface-container-lowest p-4 flex flex-col gap-2 shadow-sm">
                            <div class="flex items-center justify-between gap-2">
                                <div class="flex items-center gap-2">
                                    <span class="font-headline text-headline-md text-light-on-surface tabular-nums" x-text="order.queue_number"></span>
                                    <template x-if="order.pager_number">
                                        <span class="px-2 py-1 rounded-full bg-amber-tint text-on-amber-tint border border-amber-accent font-label text-label-sm tabular-nums" x-text="order.pager_number"></span>
                                    </template>
                                </div>
                                <span class="px-2 py-1 rounded-full border font-label text-label-sm tabular-nums"
                                      :class="order.remaining_minutes <= 0
                                          ? 'bg-rose-alert-bg text-rose-alert-text border-rose-alert-border'
                                          : 'bg-amber-tint text-on-amber-tint border-amber-accent'"
                                      x-text="order.remaining_minutes <= 0
                                          ? 'Lewat ' + Math.abs(order.remaining_minutes) + ' mnt'
                                          : 'Sisa ' + order.remaining_minutes + ' mnt'"></span>
                            </div>
                            <p class="font-body text-body-md text-light-on-surface-variant tabular-nums"
                               x-text="order.order_channel + ' · ' + order.total_cups + ' Cup'"></p>
                            <template x-if="order.customer_name">
                                <p class="font-label text-label-sm text-light-on-surface-variant" x-text="order.customer_name"></p>
                            </template>
                            <button
                                type="button"
                                @click="completePreparation(order.id)"
                                class="w-full min-h-10 px-4 rounded-xl bg-cta-emerald text-on-cta font-label text-label-md hover:opacity-95 transition-opacity"
                            >✓ Pesanan Siap</button>
                        </article>
                    </template>
                </div>

                {{-- TAB: Siap Diambil --}}
                <div x-show="drawerTab === 'ready'" x-cloak class="flex flex-col gap-4">
                    <template x-if="readyOrders.length === 0">
                        <p class="text-center font-body text-body-md text-muted-stone py-8">Belum ada pesanan siap diambil.</p>
                    </template>
                    <template x-for="order in readyOrders" :key="order.id">
                        <article class="rounded-xl border border-emerald-border bg-emerald-tint p-4 flex flex-col gap-2 shadow-sm">
                            <div class="flex items-center gap-2">
                                <span class="font-headline text-headline-md text-light-on-surface tabular-nums" x-text="order.queue_number"></span>
                                <template x-if="order.pager_number">
                                    <span class="px-2 py-1 rounded-full bg-amber-tint text-on-amber-tint border border-amber-accent font-label text-label-sm tabular-nums" x-text="order.pager_number"></span>
                                </template>
                            </div>
                            <p class="font-body text-body-md text-light-on-surface-variant"
                               x-text="order.order_channel + (order.customer_name ? ' · ' + order.customer_name : '')"></p>
                            <button
                                type="button"
                                @click="markPickedUp(order.id)"
                                class="w-full min-h-10 px-4 rounded-xl bg-light-primary text-light-on-primary font-label text-label-md hover:opacity-95 transition-opacity"
                            >Serahkan</button>
                        </article>
                    </template>
                </div>

            </div>
        </aside>
    </div>

    {{-- ═══════════════════════════════════════════════════════════════════
         THERMAL RECEIPT AREA (hidden on-screen, visible on print @ 58mm)
         ═══════════════════════════════════════════════════════════════════ --}}
    <div id="thermal-receipt" class="hidden print:block" aria-hidden="true">
        <template x-if="lastOrder">
            <div>
                {{-- SLIP 1: CUSTOMER RECEIPT --}}
                <article class="w-[58mm] bg-white text-black px-2 py-3 flex flex-col gap-2 font-mono tabular-nums">
                    <header class="text-center flex flex-col items-center gap-0.5 pb-2 border-b border-dashed border-black">
                        <h1 class="text-base font-bold tracking-wider uppercase">KOPITIME POS</h1>
                        <p class="text-[10px]">Specialty Coffee &amp; Roastery</p>
                    </header>

                    <section class="flex flex-col items-center gap-0.5 pb-2 border-b border-dashed border-black text-[10px] text-center">
                        <span class="font-bold" x-text="lastOrder ? lastOrder.date_time : ''"></span>
                        <span x-text="lastOrder ? ((lastOrder.order_channel_label ?? lastOrder.order_channel) + (lastOrder.customer_name ? ' · ' + lastOrder.customer_name : '')) : ''"></span>
                    </section>

                    <section class="text-center flex flex-col items-center gap-1 pb-2 border-b border-dashed border-black">
                        <span class="text-[10px] uppercase tracking-widest">NOMOR ANTREAN</span>
                        <span class="text-2xl font-bold leading-none tracking-tight py-0.5" x-text="lastOrder ? lastOrder.queue_number : ''"></span>
                        <span x-show="lastOrder && lastOrder.pager_number"
                              class="px-2 py-0.5 border border-black text-[10px] font-bold tracking-wider uppercase"
                              x-text="'PAGER / MEJA: ' + (lastOrder ? lastOrder.pager_number : '-')"></span>
                        <p class="text-[10px]" x-text="'Estimasi Siap: ± ' + (lastOrder ? formatMinutes(lastOrder.predicted_prep_min) : '12') + ' Menit'"></p>
                    </section>

                    <section class="flex flex-col gap-2 pb-2 border-b border-dashed border-black text-[10px]">
                        <template x-for="item in (lastOrder ? lastOrder.items : [])" :key="item.id">
                            <div class="flex flex-col gap-0.5">
                                <div class="flex items-start justify-between gap-2">
                                    <span class="font-bold" x-text="item.qty + 'x ' + item.name"></span>
                                    <span class="font-bold shrink-0" x-text="'— ' + formatRupiah(item.price * item.qty)"></span>
                                </div>
                                <span x-show="item.note" class="pl-2" x-text="'* ' + item.note"></span>
                            </div>
                        </template>
                    </section>

                    <section class="flex flex-col gap-1 pb-2 border-b border-dashed border-black text-[10px]">
                        <div class="flex items-center justify-between gap-2 font-bold">
                            <span x-text="'TOTAL (' + (lastOrder ? lastOrder.total_cups : 0) + ' Cup):'"></span>
                            <span x-text="formatRupiah(lastOrder ? lastOrder.total_amount : 0)"></span>
                        </div>
                        <div class="flex items-center justify-between gap-2">
                            <span x-text="lastOrder ? ((lastOrder.payment_method_label ?? lastOrder.payment_method) + ':') : ''"></span>
                            <span class="font-bold" x-text="formatRupiah(lastOrder ? lastOrder.paid : 0)"></span>
                        </div>
                        <div x-show="lastOrder && lastOrder.payment_method === cashMethodValue" class="flex items-center justify-between gap-2 font-bold">
                            <span>Kembalian:</span>
                            <span x-text="formatRupiah(lastOrder ? lastOrder.change : 0)"></span>
                        </div>
                    </section>

                    <footer class="text-center pt-1">
                        <p class="text-[10px] font-bold">Terima Kasih!</p>
                    </footer>
                </article>

                {{-- SLIP 2: BARISTA TICKET --}}
                <template x-if="shiftSetting.queue_mode === 'pager' || (lastOrder && lastOrder.auto_print)">
                    <article class="w-[58mm] bg-white text-black px-2 py-3 flex flex-col gap-3 font-mono tabular-nums page-break-before"
                             style="page-break-before: always; break-before: page;">
                        <div class="border-t border-dashed border-black pt-1 text-center text-[10px]">- - - - - - - - - - - - - - - - - - - -</div>
                        <div class="bg-black text-white py-1 px-2 text-center">
                            <span class="text-[10px] font-bold tracking-wider uppercase">*** TIKET BARISTA ***</span>
                        </div>

                        <header class="text-center flex flex-col items-center gap-1 pb-2 border-b border-dashed border-black">
                            <h2 class="text-base font-bold tracking-tight"
                                x-text="lastOrder ? (lastOrder.queue_number + (lastOrder.pager_number ? ' · PAGER ' + lastOrder.pager_number : '')) : ''"></h2>
                            <p class="text-[10px] font-bold tracking-wider uppercase"
                               x-text="lastOrder ? (String(lastOrder.order_channel_label ?? lastOrder.order_channel).toUpperCase() + ' · ' + lastOrder.time_only + ' WIB') : ''"></p>
                        </header>

                        <section class="flex flex-col gap-2 py-1">
                            <template x-for="item in (lastOrder ? lastOrder.items : [])" :key="item.id">
                                <div class="flex flex-col gap-0.5">
                                    <p class="text-sm font-bold leading-snug" x-text="'[ ] ' + item.qty + 'x ' + item.name"></p>
                                    <p x-show="item.note" class="text-[10px] font-bold pl-3" x-text="'>> CATATAN: ' + item.note"></p>
                                </div>
                            </template>
                        </section>

                        <footer class="pt-2 border-t border-dashed border-black text-center">
                            <p class="text-[10px] font-bold"
                               x-text="'Total: ' + (lastOrder ? lastOrder.total_cups : 0) + ' Cup · Target: ' + (lastOrder ? lastOrder.target_time : '-') + ' WIB'"></p>
                        </footer>
                    </article>
                </template>
            </div>
        </template>
    </div>

    {{-- Print styles --}}
    <style>
        @media print {
            @page { margin: 0; size: 58mm auto; }
            body { background: #FFFFFF !important; }
            body * { visibility: hidden; }
            #thermal-receipt, #thermal-receipt * { visibility: visible; }
            #thermal-receipt {
                display: block !important;
                position: absolute;
                left: 0;
                top: 0;
                width: 58mm;
            }
            .no-print { display: none !important; }
        }
    </style>

    <script>
        function posCashier(initial) {
            return {
                // Server-injected state
                menus: initial.menus || [],
                shiftSetting: initial.shiftSetting || { weather: 'Clear', active_baristas: 2, queue_mode: 'display' },
                activeOrdersCount: initial.activeOrdersCount || 0,
                activeOrders: initial.activeOrders || [],
                showQueueDrawer: initial.showQueueDrawer || false,
                lastOrder: initial.lastOrder || null,
                showSuccessModal: initial.showSuccessModal || false,
                checkoutError: initial.checkoutError || null,

                // Categories & channels
                categories: ['Semua', 'Kopi', 'Non-Kopi', 'Snack'],
                selectedCategory: 'Semua',
                channels: [
                    { value: 'dine_in', label: 'Dine-in' },
                    { value: 'takeaway', label: 'Takeaway' },
                    { value: 'group_ojol', label: 'Grup / Ojol' },
                ],
                orderChannel: 'dine_in',

                // Payment methods
                paymentMethods: initial.paymentMethods || [],
                paymentMethod: initial.cashMethodValue || '',
                cashMethodValue: initial.cashMethodValue || '',

                // Form state
                customerName: '',
                pagerNumber: '',
                autoPrint: true,

                // Cash input
                cashPaid: 0,
                cashInputDisplay: '',
                activeCashPill: null,

                // Modals
                showPaymentModal: false,
                showNoteModal: false,
                drawerTab: 'preparing',
                editingItem: null,
                editingNoteText: '',
                isSubmitting: false,

                // Cart
                cart: [],

                // ═══════════════ Derived state ═══════════════
                get filteredMenus() {
                    if (this.selectedCategory === 'Semua') return this.menus;
                    return this.menus.filter(m => m.category === this.selectedCategory);
                },
                get totalItems() {
                    return this.cart.reduce((s, i) => s + i.qty, 0);
                },
                get subtotal() {
                    return this.cart.reduce((s, i) => s + (i.price * i.qty), 0);
                },
                get cashChange() {
                    return this.cashPaid - this.subtotal;
                },
                get canConfirmPayment() {
                    if (this.cart.length === 0) return false;
                    if (this.paymentMethod === this.cashMethodValue && this.cashPaid < this.subtotal) return false;
                    return true;
                },
                get preparingOrders() {
                    return this.activeOrders.filter(o => o.status === 'preparing');
                },
                get readyOrders() {
                    return this.activeOrders.filter(o => o.status === 'ready');
                },

                // ═══════════════ Helpers ═══════════════
                formatRupiah(v) {
                    return 'Rp ' + Number(v || 0).toLocaleString('id-ID');
                },
                formatMinutes(m) {
                    const n = Number(m || 0);
                    return (Math.round(n * 10) / 10).toLocaleString('id-ID');
                },
                channelLabel() {
                    const found = this.channels.find(c => c.value === this.orderChannel);
                    return found ? found.label : this.orderChannel;
                },
                paymentMethodLabel() {
                    const found = this.paymentMethods.find(p => p.value === this.paymentMethod);
                    return found ? found.label : this.paymentMethod;
                },
                pagerPlaceholder() {
                    if (this.orderChannel === 'group_ojol') return 'Kode Ojol / Meja';
                    return 'Contoh: 04 atau Meja 02';
                },
                getCartQty(menuId) {
                    const f = this.cart.find(i => i.id === menuId);
                    return f ? f.qty : 0;
                },

                // ═══════════════ Cart mutations ═══════════════
                addToCart(menu) {
                    const existing = this.cart.find(i => i.id === menu.id);
                    if (existing) {
                        existing.qty += 1;
                    } else {
                        this.cart.push({
                            id: menu.id,
                            name: menu.name,
                            price: menu.price,
                            qty: 1,
                            note: '',
                        });
                    }
                    this.recalcCashIfExact();
                },
                incrementQty(menuId) {
                    const e = this.cart.find(i => i.id === menuId);
                    if (e) { e.qty += 1; this.recalcCashIfExact(); }
                },
                decrementQty(menuId) {
                    const idx = this.cart.findIndex(i => i.id === menuId);
                    if (idx === -1) return;
                    if (this.cart[idx].qty > 1) {
                        this.cart[idx].qty -= 1;
                    } else {
                        this.cart.splice(idx, 1);
                    }
                    this.recalcCashIfExact();
                },
                clearCart() {
                    this.cart = [];
                    this.cashPaid = 0;
                    this.cashInputDisplay = '';
                    this.activeCashPill = null;
                    this.checkoutError = null;
                },
                recalcCashIfExact() {
                    if (this.activeCashPill === 'exact') this.setCashExact();
                },

                // ═══════════════ Note editor ═══════════════
                openNoteEditor(item) {
                    this.editingItem = item;
                    this.editingNoteText = item.note || '';
                    this.showNoteModal = true;
                },
                saveItemNote() {
                    if (this.editingItem) {
                        this.editingItem.note = this.editingNoteText.trim();
                    }
                    this.showNoteModal = false;
                    this.editingItem = null;
                    this.editingNoteText = '';
                },

                // ═══════════════ Cash handling ═══════════════
                setCashExact() {
                    this.activeCashPill = 'exact';
                    this.cashPaid = this.subtotal;
                    this.cashInputDisplay = this.subtotal > 0 ? this.subtotal.toLocaleString('id-ID') : '';
                },
                setCashPreset(amount) {
                    this.activeCashPill = amount;
                    this.cashPaid = amount;
                    this.cashInputDisplay = amount.toLocaleString('id-ID');
                },
                handleCashInput(raw) {
                    this.activeCashPill = null;
                    const digits = String(raw).replace(/\D/g, '');
                    const num = Number(digits || '0');
                    this.cashPaid = num;
                    this.cashInputDisplay = num > 0 ? num.toLocaleString('id-ID') : '';
                },

                // ═══════════════ Payment modal ═══════════════
                openPaymentModal() {
                    if (this.cart.length === 0) return;
                    this.checkoutError = null;
                    if (this.paymentMethod === this.cashMethodValue && (this.cashPaid === 0 || this.activeCashPill === null)) {
                        this.setCashExact();
                    }
                    this.showPaymentModal = true;
                },

                // ═══════════════ Checkout ═══════════════
                processCheckout() {
                    if (!this.canConfirmPayment || this.isSubmitting) return;
                    this.isSubmitting = true;
                    this.checkoutError = null;

                    const items = this.cart.map(i => ({
                        menu_id: i.id,
                        quantity: i.qty,
                        notes: i.note ? i.note : null,
                    }));

                    this.$wire
                        .checkout(
                            items,
                            this.orderChannel,
                            this.paymentMethod,
                            this.customerName.trim(),
                            this.pagerNumber.trim(),
                            this.cashPaid,
                            this.autoPrint
                        )
                        .then(() => {
                            this.isSubmitting = false;

                            this.checkoutError = this.$wire.checkoutError;
                            this.lastOrder = this.$wire.lastOrder;
                            this.showSuccessModal = this.$wire.showSuccessModal;
                            this.activeOrdersCount = this.$wire.activeOrdersCount;

                            if (this.showSuccessModal && this.lastOrder) {
                                this.showPaymentModal = false;
                                if (this.lastOrder.auto_print) {
                                    this.$nextTick(() => {
                                        window.print();
                                    });
                                }
                            }
                        })
                        .catch(err => {
                            this.isSubmitting = false;
                            this.checkoutError = err?.message || 'Terjadi kesalahan. Coba lagi.';
                        });
                },

                onCheckoutSucceeded(detail) {
                    this.isSubmitting = false;
                    this.lastOrder = detail?.lastOrder ?? this.$wire.lastOrder;
                    this.showSuccessModal = true;
                    this.showPaymentModal = false;
                    this.checkoutError = null;

                    if (this.lastOrder && this.lastOrder.auto_print) {
                        this.$nextTick(() => {
                            window.print();
                        });
                    }
                },
                onCheckoutFailed(detail) {
                    this.isSubmitting = false;
                    this.checkoutError = detail?.message || 'Terjadi kesalahan. Coba lagi.';
                },

                // ═══════════════ Success modal ═══════════════
                startNewTransaction() {
                    this.showSuccessModal = false;
                    this.showPaymentModal = false;
                    this.cart = [];
                    this.customerName = '';
                    this.pagerNumber = '';
                    this.orderChannel = 'dine_in';
                    this.paymentMethod = this.cashMethodValue;
                    this.cashPaid = 0;
                    this.cashInputDisplay = '';
                    this.activeCashPill = null;
                    this.lastOrder = null;
                    this.checkoutError = null;
                    this.$wire.closeSuccessModal();
                },
                printReceipt() {
                    window.print();
                },

                // ═══════════════ Queue Drawer ═══════════════
                openQueueDrawer() {
                    this.showQueueDrawer = true;
                    this.$wire.openQueueDrawer().then(() => {
                        this.activeOrders = this.$wire.activeOrders || [];
                        this.activeOrdersCount = this.$wire.activeOrdersCount ?? this.activeOrdersCount;
                    });
                },
                closeQueueDrawer() {
                    this.showQueueDrawer = false;
                    this.$wire.closeQueueDrawer();
                },
                completePreparation(orderId) {
                    this.$wire.completePreparation(orderId).then(() => {
                        this.activeOrders = this.$wire.activeOrders || [];
                        this.activeOrdersCount = this.$wire.activeOrdersCount ?? this.activeOrdersCount;
                    });
                },
                markPickedUp(orderId) {
                    this.$wire.markPickedUp(orderId).then(() => {
                        this.activeOrders = this.$wire.activeOrders || [];
                        this.activeOrdersCount = this.$wire.activeOrdersCount ?? this.activeOrdersCount;
                    });
                },

                // ═══════════════ Sync from server ═══════════════
                syncFromServer() {
                    this.menus = this.$wire.menus ?? this.menus;
                    this.shiftSetting = this.$wire.shiftSetting ?? this.shiftSetting;
                    this.activeOrdersCount = this.$wire.activeOrdersCount ?? this.activeOrdersCount;
                    this.activeOrders = this.$wire.activeOrders ?? this.activeOrders;
                    this.showQueueDrawer = this.$wire.showQueueDrawer ?? this.showQueueDrawer;
                    this.lastOrder = this.$wire.lastOrder ?? this.lastOrder;
                    this.showSuccessModal = this.$wire.showSuccessModal ?? this.showSuccessModal;
                    this.checkoutError = this.$wire.checkoutError ?? this.checkoutError;
                },
                refreshQueueCount() {
                    this.$wire.refreshQueueCount().then(() => {
                        this.activeOrdersCount = this.$wire.activeOrdersCount;
                    });
                },
            };
        }
    </script>
</div>