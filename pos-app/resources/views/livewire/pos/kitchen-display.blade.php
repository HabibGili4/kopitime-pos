<?php

use App\Actions\CompleteOrderPreparationAction;
use App\Actions\MarkOrderPickedUpAction;
use App\Enums\OrderChannel;
use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\ShiftSetting;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Component;

new #[Layout('components.layouts.app')] class extends Component
{
    #[Computed]
    public function preparingOrders()
    {
        return Order::with('items.menu')
            ->where('status', OrderStatus::Preparing)
            ->orderBy('started_at')
            ->limit(20)
            ->get();
    }

    #[Computed]
    public function readyOrders()
    {
        return Order::with('items.menu')
            ->where('status', OrderStatus::Ready)
            ->orderByDesc('completed_at')
            ->limit(20)
            ->get();
    }

    #[Computed]
    public function shiftSetting(): array
    {
        $shift = ShiftSetting::current();

        return [
            'weather' => $shift->weather,
            'active_baristas' => (int) $shift->active_baristas,
            'queue_mode' => $shift->queue_mode,
        ];
    }

    /**
     * Status urgensi kartu berdasarkan sisa waktu.
     *
     * - overdue  : sisa <= 0 (terlambat)
     * - warning  : sisa 0–3 menit (mepet)
     * - safe     : sisa > 3 menit (aman)
     */
    public function urgency(Order $order): string
    {
        $predicted = (float) $order->predicted_prep_min;
        $endedAt = $order->started_at->copy()->addMinutes((int) round($predicted));
        $remaining = now('Asia/Jakarta')->diffInMinutes($endedAt, false);

        if ($remaining <= 0) {
            return 'overdue';
        }

        if ($remaining <= 3) {
            return 'warning';
        }

        return 'safe';
    }

    public function remainingLabel(Order $order): string
    {
        $predicted = (float) $order->predicted_prep_min;
        $endedAt = $order->started_at->copy()->addMinutes((int) round($predicted));
        $remaining = now('Asia/Jakarta')->diffInMinutes($endedAt, false);

        if ($remaining <= 0) {
            return 'Telat ' . abs((int) $remaining) . ' mnt';
        }

        return 'Sisa ' . (int) $remaining . ' mnt';
    }

    public function channelLabel(Order $order): string
    {
        $channel = $order->order_channel;

        return match ($channel) {
            OrderChannel::DineIn => 'Dine-in',
            OrderChannel::Takeaway => 'Takeaway',
            OrderChannel::GroupOjol => 'Grup / Ojol',
            default => (string) $channel,
        };
    }

    /**
     * Durasi aktual (menit) sejak started_at — untuk tombol "Selesaikan (Lupa Tutup)".
     */
    public function elapsedMinutes(Order $order): float
    {
        return round($order->started_at->diffInMinutes(now('Asia/Jakarta'), true), 1);
    }

    public function completePreparation(int $orderId): void
    {
        app(CompleteOrderPreparationAction::class)(Order::findOrFail($orderId));

        unset($this->preparingOrders, $this->readyOrders);
    }

    public function completeAsOutlier(int $orderId): void
    {
        app(CompleteOrderPreparationAction::class)(
            Order::findOrFail($orderId),
            forceOutlier: true,
        );

        unset($this->preparingOrders, $this->readyOrders);
    }

    public function markPickedUp(int $orderId): void
    {
        app(MarkOrderPickedUpAction::class)(Order::findOrFail($orderId));

        unset($this->preparingOrders, $this->readyOrders);
    }

    public function render()
    {
        return view('livewire.pos.kitchen-display');
    }
};
?>

<div
    wire:poll.5s.keep-alive
    class="min-h-screen lg:h-screen lg:overflow-hidden flex flex-col"
>
    {{-- ═══════════════════════════════════════════════════════════════
         TOPBAR (56px)
         ═══════════════════════════════════════════════════════════════ --}}
    <header class="h-[56px] shrink-0 px-6 bg-light-surface-container-lowest border-b border-light-outline-variant flex items-center justify-between gap-4">
        <div class="flex items-center gap-4">
            <div class="flex items-center gap-2">
                <div class="w-8 h-8 rounded-lg bg-light-primary text-light-on-primary flex items-center justify-center">
                    <span class="material-symbols-outlined text-base" aria-hidden="true">local_cafe</span>
                </div>
                <h1 class="font-headline text-headline-md text-light-on-surface">KopiTime Kitchen · Antrean Dapur</h1>
            </div>

            <span role="status" class="inline-flex items-center px-2 py-1 rounded-full bg-light-surface-container text-light-on-surface border border-light-outline-variant font-label text-label-sm tabular-nums">
                <span>{{ $this->preparingOrders->count() }} Sedang Diracik</span>
            </span>
        </div>

        <div class="flex items-center gap-2">
            <div class="inline-flex items-center gap-1 px-2 py-1 rounded-full bg-light-surface-container text-light-on-surface border border-light-outline-variant font-mono text-label-md tabular-nums">
                <span class="material-symbols-outlined text-body-md text-light-on-surface-variant" aria-hidden="true">schedule</span>
                <span>{{ now('Asia/Jakarta')->format('H:i') }} WIB</span>
            </div>

            <span role="status" class="inline-flex items-center gap-1 px-2 py-1 rounded-full bg-light-surface-container text-light-on-surface-variant border border-light-outline-variant font-label text-label-sm">
                <span class="material-symbols-outlined text-body-md" aria-hidden="true">
                    {{ $this->shiftSetting['weather'] === 'Rainy' ? 'water_drop' : 'wb_sunny' }}
                </span>
                <span>{{ $this->shiftSetting['active_baristas'] }} Barista · {{ $this->shiftSetting['weather'] === 'Rainy' ? 'Hujan' : 'Cerah' }}</span>
            </span>
        </div>
    </header>

    {{-- ═══════════════════════════════════════════════════════════════
         SPLIT WORKSPACE: 75% Preparing | 25% Ready Sidebar
         ═══════════════════════════════════════════════════════════════ --}}
    <div class="flex-1 min-h-0 flex flex-col lg:flex-row">

        {{-- ─── LEFT: Preparing Tickets (FIFO) ─── --}}
        <main class="w-full lg:w-[75%] min-h-0 p-6 overflow-y-auto">
            @if ($this->preparingOrders->isEmpty())
                <div class="flex flex-col items-center justify-center text-center py-24 gap-2">
                    <div class="w-16 h-16 rounded-2xl bg-light-surface-container border border-light-outline-variant flex items-center justify-center text-muted-stone">
                        <span class="material-symbols-outlined text-[32px]" aria-hidden="true">local_cafe</span>
                    </div>
                    <p class="font-title text-title-md text-light-on-surface">Belum ada pesanan yang diracik</p>
                    <p class="font-body text-body-md text-light-on-surface-variant">Pesanan baru dari kasir akan muncul otomatis di sini.</p>
                </div>
            @else
                <section aria-label="Antrean Tiket Pesanan FIFO" class="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 gap-4 items-stretch">
                    @foreach ($this->preparingOrders as $order)
                        @php
                            $urgency = $this->urgency($order);
                            $headerBg = match ($urgency) {
                                'overdue' => 'bg-rose-700 text-white',
                                'warning' => 'bg-amber-600 text-white',
                                default   => 'bg-emerald-800 text-white',
                            };
                            $channelLabel = $this->channelLabel($order);
                            $channelClass = $order->order_channel === OrderChannel::Takeaway
                                ? 'bg-sky-100 text-sky-800 border border-sky-200'
                                : ($order->order_channel === OrderChannel::GroupOjol
                                    ? 'bg-orange-100 text-orange-800 border border-orange-200'
                                    : 'bg-white/90 text-light-on-surface');
                            $isOutlier = $this->elapsedMinutes($order) > 60;
                        @endphp

                        <article
                            wire:key="preparing-{{ $order->id }}"
                            class="bg-light-surface-container-lowest rounded-xl border border-light-outline-variant shadow-sm flex flex-col h-full overflow-hidden"
                        >
                            {{-- Colored Status Header --}}
                            <div class="{{ $headerBg }} p-4 flex flex-col gap-2">
                                <div class="flex items-center justify-between gap-2">
                                    <span class="font-headline text-2xl font-bold tabular-nums leading-none">{{ $order->queue_number }}</span>
                                    <span class="inline-flex items-center px-2 py-1 rounded-full {{ $channelClass }} font-label text-label-sm">
                                        {{ $channelLabel }}
                                    </span>
                                </div>

                                {{-- Identitas panggilan pelanggan --}}
                                @if ($order->pager_number || $order->customer_name)
                                    <div class="flex flex-wrap items-center gap-1.5 text-label-sm">
                                        @if ($order->pager_number)
                                            <span class="inline-flex items-center px-2 py-0.5 rounded-full bg-white/95 text-light-on-surface font-mono font-bold tabular-nums">
                                                {{ $order->pager_number }}
                                            </span>
                                        @endif
                                        @if ($order->customer_name)
                                            <span class="font-label font-semibold text-white/95">{{ $order->customer_name }}</span>
                                        @endif
                                    </div>
                                @endif

                                <div class="flex items-center gap-1">
                                    <span class="material-symbols-outlined text-body-md" aria-hidden="true">
                                        {{ $urgency === 'overdue' ? 'warning' : ($urgency === 'warning' ? 'schedule' : 'timer') }}
                                    </span>
                                    <span class="font-label text-label-md tabular-nums">{{ $this->remainingLabel($order) }}</span>
                                </div>
                            </div>

                            {{-- Order Items (scrollable if very long) --}}
                            <div class="p-4 flex-1 flex flex-col gap-2 min-h-0">
                                <ul class="flex flex-col divide-y divide-light-outline-variant max-h-64 overflow-y-auto">
                                    @foreach ($order->items as $item)
                                        @php
                                            $qty = (int) $item->quantity;
                                            $qtyClass = $qty > 1
                                                ? 'bg-amber-500 text-white'
                                                : 'bg-light-surface-container text-light-on-surface';
                                        @endphp
                                        <li class="py-2 first:pt-0 flex flex-col gap-1">
                                            <div class="flex items-center gap-2">
                                                <span class="inline-flex items-center justify-center min-w-[36px] h-7 px-2 rounded-md font-mono text-base font-bold tabular-nums {{ $qtyClass }}">
                                                    {{ $qty }}x
                                                </span>
                                                <span class="font-body text-body-lg font-medium text-light-on-surface">{{ $item->menu?->name ?? 'Menu' }}</span>
                                            </div>
                                            @if ($item->notes)
                                                <div class="ml-11 inline-flex items-start gap-1 px-2 py-1 rounded-md bg-amber-50 border border-amber-200 text-amber-900 text-sm font-medium w-fit">
                                                    <span class="material-symbols-outlined text-[16px] leading-none mt-px" aria-hidden="true">edit_note</span>
                                                    <span>{{ $item->notes }}</span>
                                                </div>
                                            @endif
                                        </li>
                                    @endforeach
                                </ul>
                            </div>

                            {{-- Action Footer --}}
                            <div class="p-4 pt-0 flex flex-col gap-2 mt-auto">
                                <button
                                    type="button"
                                    wire:click="completePreparation({{ $order->id }})"
                                    wire:loading.attr="disabled"
                                    wire:target="completePreparation({{ $order->id }})"
                                    class="w-full min-h-12 px-4 rounded-lg bg-cta-emerald text-on-cta font-label text-label-lg flex items-center justify-center gap-2 transition-colors hover:bg-kds-safe focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-light-primary disabled:opacity-60"
                                >
                                    <span class="material-symbols-outlined text-title-md" aria-hidden="true">check</span>
                                    <span>Pesanan Siap</span>
                                </button>

                                @if ($isOutlier)
                                    <button
                                        type="button"
                                        wire:click="completeAsOutlier({{ $order->id }})"
                                        wire:loading.attr="disabled"
                                        wire:target="completeAsOutlier({{ $order->id }})"
                                        wire:confirm="Pesanan ini sudah {{ $this->elapsedMinutes($order) }} menit. Tandai sebagai outlier dan selesaikan?"
                                        class="w-full min-h-9 px-3 rounded-lg border border-light-outline-variant bg-light-surface-container-lowest text-light-on-surface-variant font-label text-label-sm hover:bg-light-surface-container transition-colors"
                                    >
                                        Selesaikan (Lupa Tutup)
                                    </button>
                                @endif
                            </div>
                        </article>
                    @endforeach
                </section>
            @endif
        </main>

        {{-- ─── RIGHT: Ready Sidebar (Persistent) ─── --}}
        <aside aria-label="Siap Diambil" class="w-full lg:w-[25%] shrink-0 bg-emerald-tint border-t lg:border-t-0 lg:border-l border-emerald-border flex flex-col min-h-0">

            {{-- Sticky Header --}}
            <div class="sticky top-0 z-10 bg-emerald-tint px-4 py-4 border-b border-emerald-pill-bg flex flex-col gap-1">
                <div class="flex items-center justify-between gap-2">
                    <div class="flex items-center gap-2">
                        <span class="w-2.5 h-2.5 rounded-full bg-cta-emerald shrink-0" aria-hidden="true"></span>
                        <h2 class="font-headline text-title-md text-emerald-pill-text tracking-wide">SIAP DIAMBIL</h2>
                    </div>
                    <span class="inline-flex items-center justify-center min-w-[28px] px-2 py-1 rounded-full bg-emerald-pill-bg text-emerald-pill-text font-label text-label-sm tabular-nums">
                        {{ $this->readyOrders->count() }}
                    </span>
                </div>
                <p class="font-body text-body-md text-emerald-pill-text">Serahkan saat diambil pelanggan</p>
            </div>

            {{-- Vertical Stack of Ready Cards --}}
            <div class="p-4 flex flex-col gap-4 overflow-y-auto flex-1">
                @if ($this->readyOrders->isEmpty())
                    <div class="text-center py-8">
                        <p class="font-body text-body-md text-emerald-pill-text">Belum ada pesanan siap diambil.</p>
                    </div>
                @else
                    @foreach ($this->readyOrders as $order)
                        <article
                            wire:key="ready-{{ $order->id }}"
                            class="bg-light-surface-container-lowest rounded-xl border border-light-outline-variant border-l-4 border-l-emerald-border shadow-sm p-4 flex flex-col gap-3"
                        >
                            <div class="flex flex-col gap-1.5">
                                <div class="flex items-center justify-between gap-2">
                                    <span class="font-headline text-2xl font-bold text-light-on-surface tabular-nums leading-none">{{ $order->queue_number }}</span>
                                    @if ($order->pager_number)
                                        <span class="inline-flex items-center px-2 py-1 rounded-full bg-amber-tint text-on-amber-tint border border-amber-accent font-mono font-bold text-label-sm tabular-nums">
                                            {{ $order->pager_number }}
                                        </span>
                                    @endif
                                </div>
                                <span class="font-body text-body-md text-light-on-surface-variant">
                                    {{ $this->channelLabel($order) }}
                                    @if ($order->customer_name)
                                        · <span class="font-semibold text-light-on-surface">{{ $order->customer_name }}</span>
                                    @endif
                                    · {{ $order->total_cups }} Cup
                                </span>
                            </div>

                            <button
                                type="button"
                                wire:click="markPickedUp({{ $order->id }})"
                                wire:loading.attr="disabled"
                                wire:target="markPickedUp({{ $order->id }})"
                                class="w-full min-h-12 px-4 rounded-lg bg-light-primary text-light-on-primary font-label text-label-lg hover:opacity-90 transition-opacity focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-light-primary disabled:opacity-60"
                            >
                                Sudah Diambil
                            </button>
                        </article>
                    @endforeach
                @endif
            </div>
        </aside>
    </div>
</div>