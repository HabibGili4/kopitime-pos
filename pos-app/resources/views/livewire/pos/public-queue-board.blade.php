<?php

use App\Enums\OrderChannel;
use App\Enums\OrderStatus;
use App\Models\Order;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Component;

new #[Layout('components.layouts.app')] class extends Component
{
    private const PREPARING_LIMIT = 6;
    private const READY_LIMIT = 8;

    #[Computed]
    public function preparingOrders()
    {
        return Order::where('status', OrderStatus::Preparing)
            ->orderBy('started_at')
            ->limit(self::PREPARING_LIMIT)
            ->get();
    }

    #[Computed]
    public function preparingTotalCount(): int
    {
        return Order::where('status', OrderStatus::Preparing)->count();
    }

    #[Computed]
    public function preparingOverflowCount(): int
    {
        return max(0, $this->preparingTotalCount - self::PREPARING_LIMIT);
    }

    #[Computed]
    public function readyOrders()
    {
        return Order::where('status', OrderStatus::Ready)
            ->orderByDesc('completed_at')
            ->limit(self::READY_LIMIT)
            ->get();
    }

    #[Computed]
    public function readyTotalCount(): int
    {
        return Order::where('status', OrderStatus::Ready)->count();
    }

    #[Computed]
    public function readyOverflowCount(): int
    {
        return max(0, $this->readyTotalCount - self::READY_LIMIT);
    }

    #[Computed]
    public function preparingPayload(): array
    {
        $now = now('Asia/Jakarta');

        return $this->preparingOrders->map(function (Order $order) use ($now) {
            $estimatedEnd = $order->started_at
                ->copy()
                ->addMinutes((int) round((float) $order->predicted_prep_min));

            $channelLabel = match ($order->order_channel) {
                OrderChannel::DineIn => 'Dine-in',
                OrderChannel::Takeaway => 'Takeaway',
                OrderChannel::GroupOjol => 'Grup / Ojol',
                default => (string) $order->order_channel,
            };

            return [
                'id' => $order->id,
                'queue_number' => $order->queue_number,
                'channel_label' => $channelLabel,
                'total_cups' => (int) $order->total_cups,
                'customer_name' => $order->customer_name,
                'estimated_end_at' => $estimatedEnd->toIso8601String(),
                'remaining_minutes' => (int) $now->diffInMinutes($estimatedEnd, false),
            ];
        })->all();
    }

    #[Computed]
    public function readyPayload(): array
    {
        return $this->readyOrders->map(function (Order $order) {
            $channelLabel = match ($order->order_channel) {
                OrderChannel::DineIn => 'Dine-in',
                OrderChannel::Takeaway => 'Takeaway',
                OrderChannel::GroupOjol => 'Grup / Ojol',
                default => (string) $order->order_channel,
            };

            return [
                'id' => $order->id,
                'queue_number' => $order->queue_number,
                'customer_name' => $order->customer_name,
                'channel_label' => $channelLabel,
            ];
        })->all();
    }

    public function render()
    {
        return view('livewire.pos.public-queue-board');
    }
};
?>

<div wire:poll.5s.keep-alive class="bg-slate-100 text-slate-900 min-h-screen flex flex-col">

    {{-- TOPBAR --}}
    <header class="h-[56px] shrink-0 px-8 border-b border-slate-200 flex items-center justify-between gap-4">
        <div class="flex items-center gap-2.5">
            <div class="w-8 h-8 rounded-lg bg-slate-900 text-white flex items-center justify-center">
                <span class="material-symbols-outlined text-base" aria-hidden="true">local_cafe</span>
            </div>
            <h1 class="font-headline text-headline-md text-slate-900">KopiTime · Status Pesanan</h1>
        </div>

        <div
            x-data="clock()"
            x-init="init()"
            class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-full bg-white border border-slate-200 text-slate-900 font-mono text-label-md tabular-nums"
        >
            <span class="material-symbols-outlined text-body-md text-slate-500" aria-hidden="true">schedule</span>
            <span x-text="label">{{ now('Asia/Jakarta')->format('H:i') }}</span>
        </div>
    </header>

    {{-- TWO BALANCED COLUMNS --}}
    <main class="flex-1 grid grid-cols-1 lg:grid-cols-2">

        {{-- LEFT: SEDANG DISIAPKAN --}}
        <section aria-label="Sedang Disiapkan" class="min-h-0 flex flex-col p-6 lg:border-r lg:border-slate-300">

            <div class="flex items-center justify-between gap-4 pb-4 shrink-0">
                <h2 class="text-sm font-bold tracking-widest uppercase text-slate-500">SEDANG DISIAPKAN</h2>
                <span class="font-mono text-sm font-bold text-slate-400 tabular-nums">{{ $this->preparingTotalCount }}</span>
            </div>

            @if (empty($this->preparingPayload))
                <div class="flex-1 flex items-center justify-center">
                    <p class="text-slate-400 text-lg font-medium">Belum ada pesanan yang disiapkan</p>
                </div>
            @else
                <div class="flex-1 min-h-0 overflow-y-auto pr-1">
                    <div class="space-y-3">
                        @foreach ($this->preparingPayload as $row)
                            <div
                                wire:key="prep-{{ $row['id'] }}"
                                x-data="prepCard('{{ $row['estimated_end_at'] }}', {{ $row['remaining_minutes'] }})"
                                class="bg-white rounded-2xl px-6 py-5 border border-slate-300/80 shadow-xs flex items-center justify-between gap-4"
                            >
                                <div class="flex items-center gap-5 min-w-0">
                                    <span class="font-headline text-4xl font-black tracking-tight text-slate-900 tabular-nums leading-none shrink-0">
                                        {{ $row['queue_number'] }}
                                    </span>
                                    <div class="flex flex-col gap-0.5 min-w-0">
                                        @if ($row['customer_name'])
                                            <span class="text-xl font-semibold text-slate-700 truncate">
                                                {{ $row['customer_name'] }}
                                            </span>
                                        @endif
                                        <span class="text-sm text-slate-600 font-medium">
                                            {{ $row['channel_label'] }} · {{ $row['total_cups'] }} Cup
                                        </span>
                                    </div>
                                </div>

                                <div class="shrink-0">
                                    <span
                                        x-show="remaining <= 0"
                                        class="inline-block text-sm font-bold text-amber-900 bg-amber-100 border border-amber-300 px-3 py-1 rounded-lg"
                                    >
                                        Segera Siap
                                    </span>

                                    <span
                                        x-show="remaining > 0"
                                        class="text-lg font-bold text-slate-600 tabular-nums"
                                        x-text="'± ' + remaining + ' mnt'"
                                    ></span>
                                </div>
                            </div>
                        @endforeach
                    </div>

                    @if ($this->preparingOverflowCount > 0)
                        <div class="text-center py-3">
                            <span class="text-slate-400 text-sm font-medium">
                                +{{ $this->preparingOverflowCount }} pesanan lainnya dalam antrean
                            </span>
                        </div>
                    @endif
                </div>
            @endif
        </section>

        {{-- RIGHT: SILAKAN DIAMBIL --}}
        <section aria-label="Silakan Diambil" class="min-h-0 flex flex-col p-6 bg-emerald-50/70">

            <div class="flex items-center justify-between gap-4 pb-4 shrink-0">
                <h2 class="text-sm font-bold tracking-widest uppercase text-emerald-700">SILAKAN DIAMBIL</h2>
                <span class="font-mono text-sm font-bold text-emerald-600 tabular-nums">{{ $this->readyTotalCount }}</span>
            </div>

            @if (empty($this->readyPayload))
                <div class="flex-1 flex items-center justify-center">
                    <p class="text-slate-400 text-lg font-medium">Belum ada pesanan siap diambil</p>
                </div>
            @else
                <div class="flex-1 min-h-0 overflow-y-auto pr-1">
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                        @foreach ($this->readyPayload as $row)
                            <article
                                wire:key="ready-{{ $row['id'] }}"
                                class="bg-emerald-700 text-white rounded-2xl p-6 shadow-sm flex flex-col"
                            >
                                <span class="font-headline text-5xl sm:text-6xl font-black tracking-tight tabular-nums leading-none">
                                    {{ $row['queue_number'] }}
                                </span>
                                @if ($row['customer_name'])
                                    <span class="text-xl font-bold text-emerald-50 mt-2">
                                        {{ $row['customer_name'] }}
                                    </span>
                                @endif
                            </article>
                        @endforeach
                    </div>

                    @if ($this->readyOverflowCount > 0)
                        <div class="text-center py-3">
                            <span class="text-slate-400 text-sm font-medium">
                                +{{ $this->readyOverflowCount }} pesanan lainnya siap diambil
                            </span>
                        </div>
                    @endif
                </div>
            @endif
        </section>
    </main>

    <script>
        function prepCard(endAtIso, initialRemaining) {
            return {
                remaining: initialRemaining,
                endAtMs: new Date(endAtIso).getTime(),

                init() {
                    this.tick();
                    setInterval(() => this.tick(), 1000);
                },

                tick() {
                    const diff = Math.ceil((this.endAtMs - Date.now()) / 60000);
                    this.remaining = Math.max(0, diff);
                },
            };
        }

        function clock() {
            return {
                label: '{{ now('Asia/Jakarta')->format('H:i') }}',
                init() {
                    setInterval(() => {
                        const d = new Date();
                        this.label = String(d.getHours()).padStart(2, '0')
                            + ':' + String(d.getMinutes()).padStart(2, '0');
                    }, 1000);
                },
            };
        }
    </script>
</div>