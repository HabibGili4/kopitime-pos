<?php

use App\Actions\Order\CompleteOrderPreparationAction;
use App\Actions\Order\MarkOrderPickedUpAction;
use App\Actions\Shift\UpdateShiftSettingsAction;
use App\Enums\OrderChannel;
use App\Enums\OrderStatus;
use App\Models\Menu;
use App\Models\Order;
use App\Models\ShiftSetting;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

new #[Layout('components.layouts.app')] class extends Component
{
    #[Url]
    public string $tab = 'ringkasan';   // ringkasan | operasional | menus

    public string $period = 'today';    // today | 7d | month
    public string $auditFilter = 'all'; // all | outlier | fallback
    public string $menuFilter = 'all';  // all | Kopi | Non-Kopi | Snack

    public bool $showMenuModal = false;
    public ?int $editingMenuId = null;
    public string $menuName = '';
    public string $menuCategory = 'Kopi';
    public int|string $menuPrice = '';
    public bool $menuAvailable = true;

    // ═══════════════ TAB 1 — RINGKASAN & INSIGHT BISNIS ═══════════════

    #[Computed]
    public function financialKpis(): array
    {
        [$start, $end] = $this->periodRange();

        $orders = Order::whereBetween('started_at', [$start, $end])->get();

        $revenue = (int) $orders->sum('total_amount');
        $txCount = $orders->count();
        $cups = (int) $orders->sum('total_cups');
        $basket = $txCount > 0 ? (int) round($revenue / $txCount) : 0;

        $days = max(1, $start->diffInDays($end) + 1);
        $prevStart = $start->copy()->subDays($days);
        $prevEnd = $start->copy()->subSecond();
        $prevRevenue = (int) Order::whereBetween('started_at', [$prevStart, $prevEnd])->sum('total_amount');

        $delta = $prevRevenue > 0
            ? (int) round((($revenue - $prevRevenue) / $prevRevenue) * 100)
            : 0;

        $topMenu = Order::whereBetween('started_at', [$start, $end])
            ->with('items.menu')
            ->get()
            ->flatMap(fn ($o) => $o->items)
            ->groupBy('menu_id')
            ->map(fn ($items) => [
                'name' => $items->first()->menu?->name ?? 'Menu',
                'qty' => (int) $items->sum('quantity'),
            ])
            ->sortByDesc('qty')
            ->first();

        return [
            'revenue' => $revenue,
            'tx_count' => $txCount,
            'cups' => $cups,
            'basket' => $basket,
            'delta_percent' => $delta,
            'delta_label' => match ($this->period) {
                '7d' => 'minggu lalu',
                'month' => 'bulan lalu',
                default => 'kemarin',
            },
            'top_menu' => $topMenu,
        ];
    }

    #[Computed]
    public function hourlySalesPayload(): array
    {
        [$start, $end] = $this->periodRange();

        $orders = Order::whereBetween('started_at', [$start, $end])->get();

        $labels = [];
        $data = [];

        for ($h = 8; $h <= 21; $h++) {
            $labels[] = sprintf('%02d:00', $h);
            $data[] = (int) $orders
                ->filter(fn ($o) => (int) $o->started_at->format('H') === $h)
                ->sum('total_cups');
        }

        return [
            'labels' => array_values(array_map('strval', $labels)),
            'data' => array_values(array_map('intval', $data)),
        ];
    }

    #[Computed]
    public function channelRevenue(): array
    {
        [$start, $end] = $this->periodRange();

        $orders = Order::whereBetween('started_at', [$start, $end])->get();
        $total = (int) $orders->sum('total_amount');

        $result = [];
        foreach ([OrderChannel::DineIn, OrderChannel::Takeaway, OrderChannel::GroupOjol] as $ch) {
            $revenue = (int) $orders->filter(fn ($o) => $o->order_channel === $ch)->sum('total_amount');
            $result[] = [
                'label' => $ch->label(),
                'revenue' => $revenue,
                'percent' => $total > 0 ? (int) round(($revenue / $total) * 100) : 0,
            ];
        }

        return $result;
    }

    #[Computed]
    public function businessInsights(): array
    {
        $channels = collect($this->channelRevenue);
        $ojol = $channels->firstWhere('label', 'Grup / Ojol');
        $dineIn = $channels->firstWhere('label', 'Dine-in');

        $insights = [];

        if ($ojol && $ojol['percent'] > 25) {
            $insights[] = [
                'type' => 'amber',
                'icon' => 'info',
                'text' => "Grup / Ojol menyumbang {$ojol['percent']}% omzet namun potongan komisi ~20%. Pertimbangkan evaluasi harga atau promo khusus ojol.",
            ];
        }

        if ($dineIn && $dineIn['percent'] >= 50) {
            $insights[] = [
                'type' => 'emerald',
                'icon' => 'lightbulb',
                'text' => "Dine-in dominan ({$dineIn['percent']}% omzet). Peluang upselling snack & dessert di meja.",
            ];
        }

        if (empty($insights)) {
            $insights[] = [
                'type' => 'slate',
                'icon' => 'info',
                'text' => 'Belum ada insight signifikan hari ini — pertahankan operasional saat ini.',
            ];
        }

        return $insights;
    }

    #[Computed]
    public function topMenus(): array
    {
        [$start, $end] = $this->periodRange();

        return Order::whereBetween('started_at', [$start, $end])
            ->with('items.menu')
            ->get()
            ->flatMap(fn ($o) => $o->items)
            ->groupBy('menu_id')
            ->map(fn ($items) => [
                'name' => $items->first()->menu?->name ?? 'Menu',
                'qty' => (int) $items->sum('quantity'),
                'revenue' => (int) $items->sum('subtotal'),
            ])
            ->sortByDesc('qty')
            ->take(5)
            ->values()
            ->all();
    }

    // ═══════════════ TAB 2 — OPERASIONAL & AKURASI PREDIKSI ═══════════════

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

    #[Computed]
    public function activeOrdersCount(): int
    {
        return Order::whereIn('status', [OrderStatus::Preparing, OrderStatus::Ready])->count();
    }

    #[Computed]
    public function urgentOrders(): array
    {
        return Order::where('status', OrderStatus::Preparing)
            ->orderBy('started_at')
            ->get()
            ->filter(function (Order $o) {
                $endedAt = $o->started_at->copy()->addMinutes((int) round((float) $o->predicted_prep_min));

                return now('Asia/Jakarta')->greaterThan($endedAt);
            })
            ->map(fn ($o) => [
                'id' => $o->id,
                'queue_number' => $o->queue_number,
                'pager_number' => $o->pager_number,
                'customer_name' => $o->customer_name,
                'order_channel' => $o->order_channel instanceof OrderChannel ? $o->order_channel->label() : (string) $o->order_channel,
                'total_cups' => (int) $o->total_cups,
                'running_minutes' => round($o->started_at->diffInMinutes(now('Asia/Jakarta'), true), 1),
                'predicted_prep_min' => (float) $o->predicted_prep_min,
                'is_over_60' => $o->started_at->diffInMinutes(now('Asia/Jakarta'), true) > 60,
            ])
            ->values()
            ->all();
    }

    #[Computed]
    public function operationalMlKpis(): array
    {
        $finished = Order::whereIn('status', [OrderStatus::Ready, OrderStatus::Completed])
            ->where('is_outlier', false)
            ->whereNotNull('actual_prep_min')
            ->get();

        $avgActual = $finished->isEmpty()
            ? 0.0
            : round($finished->avg(fn ($o) => (float) $o->actual_prep_min), 1);

        $liveMae = $finished->isEmpty()
            ? 0.0
            : round($finished->avg(fn ($o) => abs((float) $o->predicted_prep_min - (float) $o->actual_prep_min)), 1);

        $onTime = $finished->filter(fn ($o) => (float) $o->actual_prep_min <= (float) $o->predicted_prep_min + 2)->count();
        $accuracyPercent = $finished->isEmpty() ? 0 : (int) round(($onTime / $finished->count()) * 100);

        $preparing = Order::where('status', OrderStatus::Preparing)->count();
        $baristas = max(1, $this->shiftSetting['active_baristas']);
        $ratio = round($preparing / $baristas, 1);
        $loadStatus = match (true) {
            $ratio < 2.5 => 'Terkendali',
            $ratio <= 4.0 => 'Padat',
            default => 'Overload',
        };

        return [
            'accuracy_percent' => $accuracyPercent,
            'live_mae' => $liveMae,
            'avg_actual' => $avgActual,
            'load_ratio' => $ratio,
            'load_status' => $loadStatus,
            'outlier_count' => Order::where('is_outlier', true)->whereDate('started_at', today('Asia/Jakarta'))->count(),
            'sample_size' => $finished->count(),
        ];
    }

    #[Computed]
    public function chartPayload(): array
    {
        $orders = Order::whereDate('started_at', today('Asia/Jakarta'))
            ->whereIn('status', [OrderStatus::Ready, OrderStatus::Completed])
            ->where('is_outlier', false)
            ->whereNotNull('actual_prep_min')
            ->orderByDesc('started_at')
            ->limit(15)
            ->get()
            ->reverse()
            ->values();

        return [
            'labels' => array_values(array_map('strval', $orders->pluck('queue_number')->all())),
            'predicted' => array_values(array_map('floatval', $orders->map(fn ($o) => (float) $o->predicted_prep_min)->all())),
            'actual' => array_values(array_map('floatval', $orders->map(fn ($o) => (float) $o->actual_prep_min)->all())),
        ];
    }

    /**
     * Rata-rata waktu per saluran — WAJIB exclude is_outlier = true.
     *
     * @return array<int, array{label:string, avg_min:float, count:int}>
     */
    #[Computed]
    public function channelPrepTime(): array
    {
        $finished = Order::whereIn('status', [OrderStatus::Ready, OrderStatus::Completed])
            ->where('is_outlier', false)
            ->whereNotNull('actual_prep_min')
            ->get();

        $result = [];
        foreach ([OrderChannel::DineIn, OrderChannel::Takeaway, OrderChannel::GroupOjol] as $ch) {
            $subset = $finished->filter(fn ($o) => $o->order_channel === $ch);
            $result[] = [
                'label' => $ch->label(),
                'avg_min' => $subset->isEmpty() ? 0.0 : round($subset->avg(fn ($o) => (float) $o->actual_prep_min), 1),
                'count' => $subset->count(),
            ];
        }

        return $result;
    }

    #[Computed]
    public function orderHistory(): array
    {
        $query = Order::whereDate('started_at', today('Asia/Jakarta'));

        if ($this->auditFilter === 'outlier') {
            $query->where('is_outlier', true);
        } elseif ($this->auditFilter === 'fallback') {
            $query->where('is_fallback', true);
        }

        return $query->orderByDesc('started_at')->limit(50)->get()->map(fn ($o) => [
            'id' => $o->id,
            'queue_number' => $o->queue_number,
            'order_channel' => $o->order_channel instanceof OrderChannel ? $o->order_channel->label() : (string) $o->order_channel,
            'total_cups' => (int) $o->total_cups,
            'status' => $o->status instanceof OrderStatus ? $o->status->value : (string) $o->status,
            'status_label' => match ($o->status) {
                OrderStatus::Preparing => 'Sedang Diracik',
                OrderStatus::Ready => 'Siap Diambil',
                OrderStatus::Completed => 'Selesai',
                default => (string) $o->status,
            },
            'predicted_prep_min' => (float) $o->predicted_prep_min,
            'actual_prep_min' => (float) ($o->actual_prep_min ?? 0),
            'is_fallback' => (bool) $o->is_fallback,
            'is_outlier' => (bool) $o->is_outlier,
            'started_at' => $o->started_at->format('H:i'),
        ])->all();
    }

    // ═══════════════ TAB 3 — MANAJEMEN MENU ═══════════════

    #[Computed]
    public function menus(): array
    {
        $query = Menu::orderBy('category')->orderBy('name');

        if ($this->menuFilter !== 'all') {
            $query->where('category', $this->menuFilter);
        }

        return $query->get()->map(fn ($m) => [
            'id' => $m->id,
            'name' => $m->name,
            'category' => $m->category,
            'price' => (int) $m->price,
            'is_available' => (bool) $m->is_available,
        ])->all();
    }

    // ═══════════════ ACTIONS ═══════════════

    public function setTab(string $tab): void
    {
        $this->tab = in_array($tab, ['ringkasan', 'operasional', 'menus'], true) ? $tab : 'ringkasan';
    }

    public function setPeriod(string $period): void
    {
        $this->period = $period;
        unset(
            $this->financialKpis,
            $this->hourlySalesPayload,
            $this->channelRevenue,
            $this->businessInsights,
            $this->topMenus,
        );
    }

    public function setAuditFilter(string $filter): void
    {
        $this->auditFilter = $filter;
        unset($this->orderHistory);
    }

    public function setMenuFilter(string $filter): void
    {
        $this->menuFilter = $filter;
        unset($this->menus);
    }

    public function updateWeather(string $weather): void
    {
        app(UpdateShiftSettingsAction::class)(weather: $weather);
        unset($this->shiftSetting, $this->operationalMlKpis);
    }

    public function incrementBaristas(): void
    {
        $current = $this->shiftSetting['active_baristas'];
        app(UpdateShiftSettingsAction::class)(activeBaristas: $current + 1);
        unset($this->shiftSetting, $this->operationalMlKpis);
    }

    public function decrementBaristas(): void
    {
        $current = $this->shiftSetting['active_baristas'];
        app(UpdateShiftSettingsAction::class)(activeBaristas: max(1, $current - 1));
        unset($this->shiftSetting, $this->operationalMlKpis);
    }

    public function updateQueueMode(string $mode): void
    {
        app(UpdateShiftSettingsAction::class)(queueMode: $mode);
        unset($this->shiftSetting);
    }

    public function completePreparation(int $orderId): void
    {
        app(CompleteOrderPreparationAction::class)(Order::findOrFail($orderId));
        unset($this->urgentOrders, $this->operationalMlKpis, $this->orderHistory, $this->activeOrdersCount);
    }

    public function forceCompleteOutlier(int $orderId): void
    {
        app(CompleteOrderPreparationAction::class)(Order::findOrFail($orderId), forceOutlier: true);
        unset($this->urgentOrders, $this->operationalMlKpis, $this->orderHistory, $this->activeOrdersCount);
    }

    public function markPickedUp(int $orderId): void
    {
        app(MarkOrderPickedUpAction::class)(Order::findOrFail($orderId));
        unset($this->urgentOrders, $this->operationalMlKpis, $this->orderHistory, $this->activeOrdersCount);
    }

    public function toggleMenuAvailability(int $menuId): void
    {
        $menu = Menu::findOrFail($menuId);
        $menu->update(['is_available' => ! $menu->is_available]);
        unset($this->menus);
    }

    public function openCreateMenuModal(): void
    {
        $this->resetValidation();
        $this->editingMenuId = null;
        $this->menuName = '';
        $this->menuCategory = 'Kopi';
        $this->menuPrice = '';
        $this->menuAvailable = true;
        $this->showMenuModal = true;
    }

    public function openEditMenuModal(int $id): void
    {
        $this->resetValidation();
        $menu = Menu::findOrFail($id);
        $this->editingMenuId = $menu->id;
        $this->menuName = $menu->name;
        $this->menuCategory = $menu->category;
        $this->menuPrice = (int) $menu->price;
        $this->menuAvailable = (bool) $menu->is_available;
        $this->showMenuModal = true;
    }

    public function saveMenu(): void
    {
        $this->menuPrice = (int) $this->menuPrice;

        $rules = [
            'menuName' => 'required|string|max:120',
            'menuCategory' => 'required|in:Kopi,Non-Kopi,Snack',
            'menuPrice' => 'required|integer|min:1000',
        ];

        if ($this->editingMenuId) {
            $rules['menuName'] = 'required|string|max:120|unique:menus,name,' . $this->editingMenuId;
        } else {
            $rules['menuName'] = 'required|string|max:120|unique:menus,name';
        }

        $this->validate($rules);

        if ($this->editingMenuId) {
            Menu::findOrFail($this->editingMenuId)->update([
                'name' => $this->menuName,
                'category' => $this->menuCategory,
                'price' => $this->menuPrice,
                'is_available' => $this->menuAvailable,
            ]);
        } else {
            Menu::create([
                'name' => $this->menuName,
                'category' => $this->menuCategory,
                'price' => $this->menuPrice,
                'is_available' => $this->menuAvailable,
            ]);
        }

        $this->showMenuModal = false;
        $this->editingMenuId = null;
        $this->reset(['menuName', 'menuCategory', 'menuPrice', 'menuAvailable']);
        unset($this->menus);
    }

    public function closeMenuModal(): void
    {
        $this->showMenuModal = false;
        $this->editingMenuId = null;
        $this->reset(['menuName', 'menuCategory', 'menuPrice', 'menuAvailable']);
        $this->resetValidation();
    }

    public function logout(): void
    {
        auth()->logout();
        session()->invalidate();
        session()->regenerateToken();

        $this->redirect(route('login'), navigate: false);
    }

    // ═══════════════ HELPERS ═══════════════

    protected function periodRange(): array
    {
        $now = now('Asia/Jakarta');

        return match ($this->period) {
            '7d' => [$now->copy()->subDays(6)->startOfDay(), $now->copy()->endOfDay()],
            'month' => [$now->copy()->startOfMonth(), $now->copy()->endOfDay()],
            default => [$now->copy()->startOfDay(), $now->copy()->endOfDay()],
        };
    }

    public function formatRupiah(int $value): string
    {
        return 'Rp ' . number_format($value, 0, ',', '.');
    }

    public function formatMinutes(float $value): string
    {
        return number_format($value, 1, ',', '.');
    }

    public function render()
    {
        $this->dispatch('kopitime-chart-updated', payload: $this->chartPayload);

        return view('livewire.admin.kopitime-dashboard');
    }
};
?>

<div
    wire:poll.10s.visible
    x-data="dashboardApp(@js([
        'tab' => $tab,
        'hourlySales' => $this->hourlySalesPayload,
        'chartPayload' => $this->chartPayload,
    ]))"
    x-init="init()"
    @kopitime-chart-updated.window="onChartUpdated($event.detail)"
    class="min-h-screen flex flex-col bg-light-background"
>
    {{-- ═══════════════ HEADER 2 TINGKAT: Baris Atas + Tab Baris Bawah ═══════════════ --}}
    <header class="shrink-0 bg-white border-b border-slate-200">

        {{-- Baris Atas: Logo + Aksi Sesi --}}
        <div class="flex items-center justify-between h-16 px-6">

            {{-- Kiri: Logo & Judul --}}
            <div class="flex items-center gap-2.5">
                <div class="w-8 h-8 rounded-lg bg-emerald-800 text-white flex items-center justify-center">
                    <span class="material-symbols-outlined text-base" aria-hidden="true">local_cafe</span>
                </div>
                <span class="text-lg font-extrabold text-slate-900">KopiTime Manager</span>
            </div>

            {{-- Kanan: Aksi Sesi --}}
            <div class="flex items-center gap-2">
                <a href="{{ route('pos.index') }}"
                class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg border border-slate-200 bg-white text-slate-700 hover:bg-slate-50 text-sm font-medium transition-colors">
                    <span>Buka Kasir (/pos)</span>
                    <span class="material-symbols-outlined text-[16px]" aria-hidden="true">open_in_new</span>
                </a>

                <button
                    type="button"
                    wire:click="logout"
                    class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg border border-rose-200 bg-rose-50 text-rose-700 hover:bg-rose-100 text-sm font-medium transition-colors"
                >
                    <span class="material-symbols-outlined text-[16px]" aria-hidden="true">logout</span>
                    <span>Keluar</span>
                </button>
            </div>
        </div>

        {{-- Baris Bawah: Navigasi Tab (rata kiri) --}}
        <nav aria-label="Navigasi Manajer" class="flex items-center gap-6 px-6 border-t border-slate-100">
            <button type="button" wire:click="setTab('ringkasan')"
                    class="py-3 text-sm font-medium border-b-2 -mb-px transition-colors {{ $tab === 'ringkasan' ? 'border-emerald-800 text-emerald-800' : 'border-transparent text-slate-500 hover:text-slate-800' }}">
                Ringkasan &amp; Insight Bisnis
            </button>
            <button type="button" wire:click="setTab('operasional')"
                    class="py-3 text-sm font-medium border-b-2 -mb-px transition-colors {{ $tab === 'operasional' ? 'border-emerald-800 text-emerald-800' : 'border-transparent text-slate-500 hover:text-slate-800' }}">
                Operasional &amp; Akurasi Prediksi
            </button>
            <button type="button" wire:click="setTab('menus')"
                    class="py-3 text-sm font-medium border-b-2 -mb-px transition-colors {{ $tab === 'menus' ? 'border-emerald-800 text-emerald-800' : 'border-transparent text-slate-500 hover:text-slate-800' }}">
                Manajemen Menu &amp; Stok
            </button>
        </nav>
    </header>

    <main class="p-6 flex flex-col gap-4 max-w-[1280px] w-full mx-auto">

        {{-- ═══════════════════════════════════════════════════════════════
             TAB 1: RINGKASAN & INSIGHT BISNIS
             ═══════════════════════════════════════════════════════════════ --}}
        <div x-show="activeTab === 'ringkasan'" class="flex flex-col gap-4">

            {{-- Filter periode --}}
            <section class="bg-light-surface-container-lowest rounded-xl border border-light-outline-variant shadow-sm px-4 py-3 flex items-center justify-between gap-4 flex-wrap">
                <div class="flex items-center gap-2">
                    <span class="material-symbols-outlined text-title-md text-light-on-surface-variant" aria-hidden="true">calendar_month</span>
                    <h1 class="font-headline text-headline-md text-light-on-surface">Ringkasan Bisnis</h1>
                </div>
                <div class="inline-flex items-center p-1 rounded-lg bg-light-surface-container border border-light-outline-variant">
                    @foreach (['today' => 'Hari Ini', '7d' => '7 Hari Terakhir', 'month' => 'Bulan Ini'] as $val => $label)
                        <button type="button" wire:click="setPeriod('{{ $val }}')"
                                class="min-h-8 px-3 rounded-md font-label text-label-sm transition-colors {{ $period === $val ? 'bg-light-primary text-light-on-primary' : 'text-light-on-surface-variant hover:text-light-on-surface' }}">
                            {{ $label }}
                        </button>
                    @endforeach
                </div>
            </section>

            {{-- 4 KPI Bisnis --}}
            <section class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 gap-4 items-stretch">

                <article class="h-full bg-light-surface-container-lowest rounded-xl border border-light-outline-variant shadow-sm p-5 flex flex-col justify-between gap-2">
                    <div class="flex items-center justify-between gap-2">
                        <span class="font-label text-label-md text-muted-stone">Omzet Kotor</span>
                        @if ($this->financialKpis['delta_percent'] != 0)
                            <span class="inline-flex items-center px-2 py-0.5 rounded-full bg-emerald-pill-bg text-emerald-pill-text font-label text-label-sm shrink-0">
                                {{ $this->financialKpis['delta_percent'] > 0 ? '▲' : '▼' }}
                                {{ abs($this->financialKpis['delta_percent']) }}%
                            </span>
                        @endif
                    </div>
                    <span class="font-headline text-3xl font-extrabold text-light-on-surface tabular-nums">
                        {{ $this->formatRupiah($this->financialKpis['revenue']) }}
                    </span>
                    <span class="font-body text-body-md text-light-on-surface-variant tabular-nums">
                        {{ $this->financialKpis['tx_count'] }} pesanan · {{ $this->financialKpis['cups'] }} cup
                    </span>
                </article>

                <article class="h-full bg-light-surface-container-lowest rounded-xl border border-light-outline-variant shadow-sm p-5 flex flex-col justify-between gap-2">
                    <span class="font-label text-label-md text-muted-stone">Total Transaksi &amp; Cup</span>
                    <span class="font-headline text-3xl font-extrabold text-light-on-surface tabular-nums">
                        {{ $this->financialKpis['tx_count'] }}
                    </span>
                    <span class="font-body text-body-md text-light-on-surface-variant tabular-nums">
                        transaksi · {{ $this->financialKpis['cups'] }} cup terjual
                    </span>
                </article>

                <article class="h-full bg-light-surface-container-lowest rounded-xl border border-light-outline-variant shadow-sm p-5 flex flex-col justify-between gap-2">
                    <span class="font-label text-label-md text-muted-stone">Rata-Rata Nilai Belanja</span>
                    <span class="font-headline text-3xl font-extrabold text-light-on-surface tabular-nums">
                        {{ $this->formatRupiah($this->financialKpis['basket']) }}
                    </span>
                    <span class="font-body text-body-md text-light-on-surface-variant tabular-nums">
                        Basket size per transaksi
                    </span>
                </article>

                <article class="h-full bg-light-surface-container-lowest rounded-xl border border-light-outline-variant shadow-sm p-5 flex flex-col justify-between gap-2">
                    <span class="font-label text-label-md text-muted-stone">Menu Terlaris</span>
                    <span class="font-headline text-xl font-extrabold text-light-on-surface">
                        {{ $this->financialKpis['top_menu']['name'] ?? '-' }}
                    </span>
                    <span class="font-body text-body-md text-light-on-surface-variant tabular-nums">
                        {{ $this->financialKpis['top_menu']['qty'] ?? 0 }} cup terjual
                    </span>
                </article>
            </section>

            {{-- Chart.js: Tren Penjualan per Jam --}}
            <section class="bg-light-surface-container-lowest rounded-xl border border-light-outline-variant shadow-sm p-5 flex flex-col gap-4">
                <div class="flex items-start justify-between gap-4 flex-wrap">
                    <div class="flex flex-col gap-0.5">
                        <h2 class="font-headline text-headline-md text-light-on-surface">Tren Penjualan per Jam</h2>
                        <p class="font-body text-mono-sm text-muted-stone">
                            Distribusi cup terjual per jam operasional (08:00–21:00) · {{ $this->financialKpis['cups'] }} cup total
                        </p>
                    </div>
                </div>
                <div class="h-[280px] w-full relative">
                    <canvas id="hourly-sales-chart" wire:ignore aria-label="Grafik tren penjualan per jam"></canvas>
                </div>
            </section>

            {{-- Channel split + Business insights + Top 5 --}}
            <section class="grid grid-cols-1 lg:grid-cols-[55fr_45fr] gap-4 items-stretch">
                <div class="flex flex-col gap-4">
                    <article class="bg-light-surface-container-lowest rounded-xl border border-light-outline-variant shadow-sm p-5 flex flex-col gap-4">
                        <h2 class="font-headline text-headline-md text-light-on-surface">Porsi Omzet per Saluran</h2>
                        <div class="flex flex-col gap-3">
                            @foreach ($this->channelRevenue as $ch)
                                <div class="flex flex-col gap-1">
                                    <div class="flex items-center justify-between">
                                        <span class="font-label text-label-md text-light-on-surface">{{ $ch['label'] }}</span>
                                        <span class="font-mono text-label-md text-light-on-surface tabular-nums font-bold">{{ $ch['percent'] }}%</span>
                                    </div>
                                    <div class="w-full h-2.5 rounded-full bg-light-surface-container overflow-hidden">
                                        <div class="h-full rounded-full bg-emerald-700" style="width: {{ $ch['percent'] }}%"></div>
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    </article>

                    {{-- Business insights dinamis --}}
                    <article class="bg-light-surface-container-lowest rounded-xl border border-light-outline-variant shadow-sm p-5 flex flex-col gap-3">
                        <h2 class="font-headline text-title-md font-bold text-light-on-surface">Insight Bisnis</h2>
                        @foreach ($this->businessInsights as $insight)
                            @php
                                $insightClass = match ($insight['type']) {
                                    'amber' => 'bg-amber-tint border-amber-accent text-on-amber-tint',
                                    'emerald' => 'bg-emerald-tint border-emerald-border text-emerald-pill-text',
                                    default => 'bg-light-surface-container border-light-outline-variant text-light-on-surface-variant',
                                };
                            @endphp
                            <div class="rounded-lg border {{ $insightClass }} px-3 py-2.5 flex items-start gap-2">
                                <span class="material-symbols-outlined text-body-md shrink-0 mt-0.5" aria-hidden="true">{{ $insight['icon'] }}</span>
                                <p class="font-body text-body-md text-pretty">{{ $insight['text'] }}</p>
                            </div>
                        @endforeach
                    </article>
                </div>

                <article class="bg-light-surface-container-lowest rounded-xl border border-light-outline-variant shadow-sm p-5 flex flex-col gap-4">
                    <h3 class="font-headline text-title-md font-bold text-light-on-surface">Top 5 Menu Terlaris</h3>
                    @forelse ($this->topMenus as $idx => $menu)
                        <div class="flex items-center justify-between gap-2 py-2 border-b border-light-outline-variant last:border-b-0">
                            <div class="flex items-center gap-2 min-w-0">
                                <span class="shrink-0 w-5 h-5 rounded-full bg-light-surface-container text-light-on-surface-variant font-label text-label-sm flex items-center justify-center tabular-nums">{{ $idx + 1 }}</span>
                                <span class="font-label text-label-md text-light-on-surface truncate">{{ $menu['name'] }}</span>
                            </div>
                            <div class="flex items-center gap-3 shrink-0">
                                <span class="font-mono text-label-md text-muted-stone tabular-nums">{{ $menu['qty'] }} cup</span>
                                <span class="font-mono text-label-md text-light-on-surface tabular-nums font-bold">{{ $this->formatRupiah($menu['revenue']) }}</span>
                            </div>
                        </div>
                    @empty
                        <p class="font-body text-body-md text-light-on-surface-variant">Belum ada penjualan di periode ini.</p>
                    @endforelse
                </article>
            </section>
        </div>

        {{-- ═══════════════════════════════════════════════════════════════
             TAB 2: OPERASIONAL & AKURASI PREDIKSI
             ═══════════════════════════════════════════════════════════════ --}}
        <div x-show="activeTab === 'operasional'" x-cloak class="flex flex-col gap-4">

            {{-- Toolbar Kontrol Shift --}}
            <section class="bg-light-surface-container-lowest rounded-xl border border-light-outline-variant shadow-sm px-4 py-3">
                <div class="flex items-center justify-between gap-4 flex-wrap">
                    <div class="flex items-center gap-3 flex-wrap">
                        {{-- Weather --}}
                        <div class="inline-flex items-center p-1 rounded-lg bg-light-surface-container border border-light-outline-variant">
                            <button type="button" wire:click="updateWeather('Clear')"
                                    class="min-h-8 px-3 rounded-md font-label text-label-sm inline-flex items-center gap-1 transition-colors {{ $this->shiftSetting['weather'] === 'Clear' ? 'bg-light-primary text-light-on-primary' : 'text-light-on-surface-variant hover:text-light-on-surface' }}">
                                <span class="material-symbols-outlined text-body-md" aria-hidden="true">wb_sunny</span>
                                <span>Cerah</span>
                            </button>
                            <button type="button" wire:click="updateWeather('Rainy')"
                                    class="min-h-8 px-3 rounded-md font-label text-label-sm inline-flex items-center gap-1 transition-colors {{ $this->shiftSetting['weather'] === 'Rainy' ? 'bg-light-primary text-light-on-primary' : 'text-light-on-surface-variant hover:text-light-on-surface' }}">
                                <span class="material-symbols-outlined text-body-md" aria-hidden="true">rainy</span>
                                <span>Hujan</span>
                            </button>
                        </div>

                        {{-- Barista stepper --}}
                        <div class="inline-flex items-center gap-2">
                            <span class="font-label text-label-sm text-muted-stone">Barista</span>
                            <div class="inline-flex items-center gap-1">
                                <button type="button" wire:click="decrementBaristas" aria-label="Kurangi jumlah barista"
                                        class="w-8 h-8 rounded-lg border border-light-outline-variant bg-light-surface-container-lowest text-light-on-surface hover:bg-light-surface-container flex items-center justify-center">
                                    <span class="material-symbols-outlined text-title-md" aria-hidden="true">remove</span>
                                </button>
                                <span class="w-6 text-center font-mono text-headline-md text-light-on-surface tabular-nums">{{ $this->shiftSetting['active_baristas'] }}</span>
                                <button type="button" wire:click="incrementBaristas" aria-label="Tambah jumlah barista"
                                        class="w-8 h-8 rounded-lg border border-light-outline-variant bg-light-surface-container-lowest text-light-on-surface hover:bg-light-surface-container flex items-center justify-center">
                                    <span class="material-symbols-outlined text-title-md" aria-hidden="true">add</span>
                                </button>
                            </div>
                            <span class="inline-flex items-center px-2.5 py-1 rounded-full border font-label text-label-sm tabular-nums {{ $this->operationalMlKpis['load_ratio'] <= 2.5 ? 'bg-emerald-tint text-emerald-pill-text border-emerald-border' : 'bg-amber-tint text-on-amber-tint border-amber-accent' }}">
                                Rasio {{ $this->formatMinutes($this->operationalMlKpis['load_ratio']) }} · {{ $this->operationalMlKpis['load_status'] }}
                            </span>
                        </div>
                    </div>

                    {{-- Queue mode --}}
                    <div class="flex items-center gap-2 flex-wrap">
                        <span class="inline-flex items-center px-3 py-1 rounded-full bg-emerald-pill-bg text-emerald-pill-text font-label text-label-sm">
                            ● Estimasi Waktu: Otomatis
                        </span>
                        <div class="inline-flex items-center p-1 rounded-lg bg-light-surface-container border border-light-outline-variant">
                            <button type="button" wire:click="updateQueueMode('display')"
                                    class="min-h-8 px-3 rounded-md font-label text-label-sm inline-flex items-center gap-1 transition-colors {{ $this->shiftSetting['queue_mode'] === 'display' ? 'bg-light-primary text-light-on-primary' : 'text-light-on-surface-variant hover:text-light-on-surface' }}">
                                <span class="material-symbols-outlined text-body-md" aria-hidden="true">tv</span>
                                <span>Layar Monitor</span>
                            </button>
                            <button type="button" wire:click="updateQueueMode('pager')"
                                    class="min-h-8 px-3 rounded-md font-label text-label-sm inline-flex items-center gap-1 transition-colors {{ $this->shiftSetting['queue_mode'] === 'pager' ? 'bg-light-primary text-light-on-primary' : 'text-light-on-surface-variant hover:text-light-on-surface' }}">
                                <span class="material-symbols-outlined text-body-md" aria-hidden="true">point_of_sale</span>
                                <span>Coaster Pager</span>
                            </button>
                        </div>
                    </div>
                </div>
            </section>

            {{-- Banner Urgent Orders --}}
            @if (! empty($this->urgentOrders))
                <section class="bg-light-surface-container-lowest rounded-xl border border-rose-alert-border shadow-sm p-5 flex flex-col gap-3">
                    <div class="flex items-center justify-between gap-4 flex-wrap">
                        <div class="flex items-center gap-2">
                            <span class="material-symbols-outlined text-title-md text-rose-alert-text" aria-hidden="true">warning</span>
                            <h2 class="font-headline text-headline-md text-light-on-surface">Antrean Melewati Estimasi — Perlu Tindakan</h2>
                        </div>
                        <span class="inline-flex items-center px-2 py-1 rounded-full bg-rose-alert-bg border border-rose-alert-border text-rose-alert-text font-label text-label-sm tabular-nums">
                            {{ count($this->urgentOrders) }} pesanan dipantau
                        </span>
                    </div>

                    <div class="overflow-x-auto">
                        <table class="w-full text-left border-collapse">
                            <thead>
                                <tr class="border-b border-light-outline-variant">
                                    <th class="py-2 pr-4 font-label text-label-sm text-muted-stone">Antrean</th>
                                    <th class="py-2 px-4 font-label text-label-sm text-muted-stone">Saluran &amp; Item</th>
                                    <th class="py-2 px-4 font-label text-label-sm text-muted-stone">Durasi Berjalan</th>
                                    <th class="py-2 px-4 font-label text-label-sm text-muted-stone">Status</th>
                                    <th class="py-2 pl-4 text-right font-label text-label-sm text-muted-stone">Tindakan Cepat</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-light-outline-variant">
                                @foreach ($this->urgentOrders as $order)
                                    <tr>
                                        <td class="py-2 pr-4 font-mono text-title-md text-light-on-surface tabular-nums whitespace-nowrap">
                                            {{ $order['queue_number'] }}
                                            @if ($order['pager_number'])
                                                · {{ $order['pager_number'] }}
                                            @endif
                                        </td>
                                        <td class="py-2 px-4 font-body text-body-md text-light-on-surface tabular-nums">
                                            {{ $order['order_channel'] }} · {{ $order['total_cups'] }} Cup
                                        </td>
                                        <td class="py-2 px-4 font-mono text-body-md text-light-on-surface tabular-nums">
                                            Berjalan {{ $this->formatMinutes($order['running_minutes']) }} mnt
                                            (Est. {{ $this->formatMinutes($order['predicted_prep_min']) }} mnt)
                                        </td>
                                        <td class="py-2 px-4">
                                            <span class="inline-flex items-center px-2 py-1 rounded-full bg-rose-alert-bg text-rose-alert-text font-label text-label-sm tabular-nums">
                                                {{ $order['is_over_60'] ? 'Melewati Batas (>60 mnt)' : 'Lewat ' . $this->formatMinutes($order['running_minutes'] - $order['predicted_prep_min']) . ' mnt' }}
                                            </span>
                                        </td>
                                        <td class="py-2 pl-4 text-right">
                                            <div class="flex items-center justify-end gap-2">
                                                <button type="button" wire:click="completePreparation({{ $order['id'] }})"
                                                        class="min-h-[36px] px-3 rounded-lg border border-light-primary bg-light-surface-container-lowest text-light-primary hover:bg-light-surface-container font-label text-label-sm transition-colors">
                                                    Tandai Siap
                                                </button>
                                                <button type="button" wire:click="forceCompleteOutlier({{ $order['id'] }})"
                                                        wire:confirm="Tandai pesanan ini sebagai outlier dan selesaikan?"
                                                        class="min-h-[36px] px-3 rounded-lg bg-kds-overdue text-on-kds-overdue font-label text-label-sm hover:opacity-90 transition-opacity">
                                                    Selesaikan (Lupa Tutup)
                                                </button>
                                            </div>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </section>
            @else
                <section class="bg-emerald-tint rounded-xl border border-emerald-border px-4 py-3 flex items-center gap-2">
                    <span class="material-symbols-outlined text-title-md text-cta-emerald" aria-hidden="true">check_circle</span>
                    <p class="font-body text-body-md text-emerald-pill-text">
                        Semua antrean berjalan sesuai estimasi. Tidak ada tindakan mendesak.
                    </p>
                </section>
            @endif

            {{-- 3 KPI Operasional & ML --}}
            <section class="grid grid-cols-1 md:grid-cols-3 gap-4 items-stretch">
                <article class="h-full bg-light-surface-container-lowest rounded-xl border border-light-outline-variant shadow-sm p-5 flex flex-col justify-between gap-2">
                    <span class="font-label text-label-md text-muted-stone">Ketepatan Janji Waktu</span>
                    <span class="font-headline text-3xl font-extrabold text-light-on-surface tabular-nums">
                        {{ $this->operationalMlKpis['accuracy_percent'] }}%
                    </span>
                    <span class="font-body text-body-md text-light-on-surface-variant tabular-nums">
                        Live MAE: ± {{ $this->formatMinutes($this->operationalMlKpis['live_mae']) }} mnt
                    </span>
                </article>

                <article class="h-full bg-light-surface-container-lowest rounded-xl border border-light-outline-variant shadow-sm p-5 flex flex-col justify-between gap-2">
                    <span class="font-label text-label-md text-muted-stone">Beban Kerja Barista</span>
                    <span class="font-headline text-3xl font-extrabold text-light-on-surface">
                        {{ $this->operationalMlKpis['load_status'] }}
                    </span>
                    <span class="font-body text-body-md text-light-on-surface-variant tabular-nums">
                        {{ $this->activeOrdersCount }} antrean aktif · {{ $this->formatMinutes($this->operationalMlKpis['load_ratio']) }} pesanan/barista
                    </span>
                </article>

                <article class="h-full bg-light-surface-container-lowest rounded-xl border border-light-outline-variant shadow-sm p-5 flex flex-col justify-between gap-2">
                    <span class="font-label text-label-md text-muted-stone">Rata-Rata Waktu Saji</span>
                    <span class="font-headline text-3xl font-extrabold text-light-on-surface tabular-nums">
                        {{ $this->formatMinutes($this->operationalMlKpis['avg_actual']) }}
                        <span class="text-base font-semibold text-light-on-surface-variant">mnt</span>
                    </span>
                    <span class="font-body text-body-md text-light-on-surface-variant tabular-nums">
                        Rata-rata non-outlier hari ini
                    </span>
                </article>
            </section>

            {{-- Chart.js: Predicted vs Actual --}}
            <section class="bg-light-surface-container-lowest rounded-xl border border-light-outline-variant shadow-sm p-5 flex flex-col gap-4">
                <div class="flex items-start justify-between gap-4 flex-wrap">
                    <div class="flex flex-col gap-0.5">
                        <h2 class="font-headline text-headline-md text-light-on-surface">Prediksi ML vs Aktual Dapur</h2>
                        <p class="font-body text-mono-sm text-muted-stone">
                            15 order selesai non-outlier terbaru hari ini · garis putus-putus = prediksi, batang = aktual
                        </p>
                    </div>
                </div>
                <div class="h-[280px] w-full relative">
                    <canvas id="predicted-vs-actual-chart" wire:ignore aria-label="Grafik perbandingan waktu prediksi vs aktual"></canvas>
                </div>
            </section>

            {{-- Grafik Rata-Rata Waktu per Saluran (non-outlier) --}}
            <section class="bg-light-surface-container-lowest rounded-xl border border-light-outline-variant shadow-sm p-5 flex flex-col gap-4">
                <div class="flex items-start justify-between gap-4 flex-wrap">
                    <div class="flex flex-col gap-0.5">
                        <h2 class="font-headline text-headline-md text-light-on-surface">Rata-Rata Waktu per Saluran</h2>
                        <p class="font-body text-mono-sm text-muted-stone">
                            Rata-rata actual_prep_min per saluran · non-outlier · target 15 mnt
                        </p>
                    </div>
                </div>
                <div class="flex flex-col gap-3">
                    @foreach ($this->channelPrepTime as $ch)
                        <div class="flex flex-col gap-1">
                            <div class="flex items-center justify-between">
                                <span class="font-label text-label-md text-light-on-surface">{{ $ch['label'] }}</span>
                                <span class="font-mono text-label-md text-muted-stone tabular-nums">
                                    {{ $this->formatMinutes($ch['avg_min']) }} mnt
                                    @if ($ch['count'] > 0)
                                        · {{ $ch['count'] }} pesanan
                                    @endif
                                </span>
                            </div>
                            <div class="w-full h-3 rounded-full bg-light-surface-container overflow-hidden">
                                <div class="h-full rounded-full {{ $ch['avg_min'] > 15 ? 'bg-amber-accent' : 'bg-emerald-700' }}"
                                     style="width: {{ min(100, ($ch['avg_min'] / 20) * 100) }}%"></div>
                            </div>
                        </div>
                    @endforeach
                </div>
            </section>

            {{-- Riwayat Pesanan Hari Ini --}}
            <section class="bg-light-surface-container-lowest rounded-xl border border-light-outline-variant shadow-sm p-5 flex flex-col gap-4">
                <div class="flex items-center justify-between gap-4 flex-wrap">
                    <h2 class="font-headline text-headline-md text-light-on-surface">Riwayat Pesanan Hari Ini</h2>
                    <div class="flex items-center gap-1 flex-wrap">
                        @foreach (['all' => 'Semua', 'outlier' => 'Lupa Ditutup', 'fallback' => 'Standar'] as $val => $label)
                            <button type="button" wire:click="setAuditFilter('{{ $val }}')"
                                    class="min-h-[36px] px-4 rounded-full font-label text-label-sm transition-colors {{ $auditFilter === $val ? 'bg-light-primary text-light-on-primary' : 'bg-light-surface-container border border-light-outline-variant text-light-on-surface hover:bg-light-surface-container-high' }}">
                                {{ $label }}
                            </button>
                        @endforeach
                    </div>
                </div>

                <div class="overflow-x-auto">
                    <table class="w-full text-left border-collapse">
                        <thead>
                            <tr class="border-b border-light-outline-variant">
                                <th class="py-2 pr-4 font-label text-label-sm text-muted-stone">Antrean</th>
                                <th class="py-2 px-4 font-label text-label-sm text-muted-stone">Saluran &amp; Item</th>
                                <th class="py-2 px-4 font-label text-label-sm text-muted-stone">Status</th>
                                <th class="py-2 px-4 font-label text-label-sm text-muted-stone">Estimasi vs. Aktual</th>
                                <th class="py-2 pl-4 font-label text-label-sm text-muted-stone">Catatan</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-light-outline-variant">
                            @forelse ($this->orderHistory as $row)
                                <tr>
                                    <td class="py-2 pr-4 font-mono text-title-md text-light-on-surface tabular-nums">{{ $row['queue_number'] }}</td>
                                    <td class="py-2 px-4 font-body text-body-md text-light-on-surface tabular-nums">{{ $row['order_channel'] }} · {{ $row['total_cups'] }} Cup</td>
                                    <td class="py-2 px-4">
                                        @php
                                            $statusClass = match ($row['status']) {
                                                'preparing' => 'bg-blue-100 text-blue-800',
                                                'ready' => 'bg-emerald-pill-bg text-emerald-pill-text',
                                                'completed' => 'bg-light-surface-container text-light-on-surface-variant',
                                                default => 'bg-light-surface-container text-light-on-surface-variant',
                                            };
                                        @endphp
                                        <span class="inline-flex items-center px-2 py-1 rounded-full font-label text-label-sm {{ $statusClass }}">
                                            {{ $row['status_label'] }}
                                        </span>
                                    </td>
                                    <td class="py-2 px-4 font-mono text-body-md text-light-on-surface tabular-nums">
                                        Est. {{ $this->formatMinutes($row['predicted_prep_min']) }} mnt
                                        @if ($row['actual_prep_min'] > 0)
                                            · Aktual {{ $this->formatMinutes($row['actual_prep_min']) }} mnt
                                            @if ($row['is_outlier'])
                                                (Tidak dihitung)
                                            @endif
                                        @endif
                                    </td>
                                    <td class="py-2 pl-4">
                                        @if ($row['is_outlier'])
                                            <span class="inline-flex items-center px-2 py-1 rounded-full font-label text-label-sm bg-rose-alert-bg text-rose-alert-text border border-rose-alert-border">
                                                Lupa Ditutup
                                            </span>
                                        @endif
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="5" class="py-8 text-center font-body text-body-md text-muted-stone">
                                        Belum ada riwayat pesanan untuk filter ini.
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </section>
        </div>

        {{-- ═══════════════════════════════════════════════════════════════
             TAB 3: MANAJEMEN MENU & STOK
             ═══════════════════════════════════════════════════════════════ --}}
        <div x-show="activeTab === 'menus'" x-cloak class="flex flex-col gap-4">

            <section class="bg-light-surface-container-lowest rounded-xl border border-light-outline-variant shadow-sm p-5 flex flex-col gap-4">
                <div class="flex items-center justify-between gap-4 flex-wrap">
                    <div class="flex flex-col gap-1">
                        <h1 class="font-headline text-headline-md text-light-on-surface">Daftar Menu &amp; Ketersediaan Kasir</h1>
                        <p class="font-body text-body-md text-muted-stone">Nonaktifkan toggle saat bahan habis; menu akan otomatis terkunci di layar kasir.</p>
                    </div>
                    <div class="flex items-center gap-2 flex-wrap">
                        <div class="flex items-center gap-1 flex-wrap">
                            @foreach (['all' => 'Semua', 'Kopi' => 'Kopi', 'Non-Kopi' => 'Non-Kopi', 'Snack' => 'Snack'] as $val => $label)
                                <button type="button" wire:click="setMenuFilter('{{ $val }}')"
                                        class="min-h-[36px] px-4 rounded-full font-label text-label-sm transition-colors {{ $menuFilter === $val ? 'bg-light-primary text-light-on-primary' : 'bg-light-surface-container border border-light-outline-variant text-light-on-surface hover:bg-light-surface-container-high' }}">
                                    {{ $label }}
                                </button>
                            @endforeach
                        </div>
                        <button type="button" wire:click="openCreateMenuModal"
                                class="min-h-[40px] px-4 rounded-lg bg-light-primary text-light-on-primary font-label text-label-md inline-flex items-center gap-1 hover:opacity-90 transition-opacity">
                            + Tambah Menu Baru
                        </button>
                    </div>
                </div>

                <div class="overflow-x-auto">
                    <table class="w-full text-left border-collapse">
                        <thead>
                            <tr class="border-b border-light-outline-variant">
                                <th class="py-2 pr-4 font-label text-label-sm text-muted-stone">Nama Menu</th>
                                <th class="py-2 px-4 font-label text-label-sm text-muted-stone">Kategori</th>
                                <th class="py-2 px-4 font-label text-label-sm text-muted-stone">Harga</th>
                                <th class="py-2 px-4 font-label text-label-sm text-muted-stone">Status di Kasir</th>
                                <th class="py-2 pl-4 text-right font-label text-label-sm text-muted-stone">Aksi</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-light-outline-variant">
                            @forelse ($this->menus as $item)
                                <tr>
                                    <td class="py-3.5 pr-4 font-title text-title-md text-light-on-surface">{{ $item['name'] }}</td>
                                    <td class="py-3.5 px-4">
                                        <span class="inline-flex items-center px-2 py-1 rounded-full bg-light-surface-container text-light-on-surface-variant border border-light-outline-variant font-label text-label-sm">
                                            {{ $item['category'] }}
                                        </span>
                                    </td>
                                    <td class="py-3.5 px-4 font-mono text-body-md text-light-on-surface tabular-nums">
                                        {{ $this->formatRupiah($item['price']) }}
                                    </td>
                                    <td class="py-3.5 px-4">
                                        <div class="inline-flex items-center gap-2">
                                            <button type="button" role="switch"
                                                    aria-checked="{{ $item['is_available'] ? 'true' : 'false' }}"
                                                    aria-label="Status stok {{ $item['name'] }}"
                                                    wire:click="toggleMenuAvailability({{ $item['id'] }})"
                                                    class="relative inline-flex h-6 w-11 shrink-0 cursor-pointer items-center rounded-full p-0.5 transition-colors {{ $item['is_available'] ? 'bg-emerald-700' : 'bg-slate-300' }}">
                                                <span class="pointer-events-none inline-block h-5 w-5 rounded-full bg-white shadow-sm transition-transform {{ $item['is_available'] ? 'translate-x-5' : 'translate-x-0' }}"></span>
                                            </button>
                                            <span class="font-label text-label-md {{ $item['is_available'] ? 'text-emerald-800' : 'text-rose-700' }}">
                                                {{ $item['is_available'] ? 'Tersedia' : 'Habis' }}
                                            </span>
                                        </div>
                                    </td>
                                    <td class="py-3.5 pl-4 text-right">
                                        <button type="button" wire:click="openEditMenuModal({{ $item['id'] }})"
                                                class="font-label text-label-md text-light-on-surface-variant hover:text-light-on-surface underline">
                                            Edit
                                        </button>
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="5" class="py-8 text-center font-body text-body-md text-muted-stone">
                                        Tidak ada menu untuk kategori ini.
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </section>
        </div>
    </main>

    {{-- ═══════════════════════════════════════════════════════════════
         MODAL: MENU FORM (Tambah / Edit) — Blade @if
         ═══════════════════════════════════════════════════════════════ --}}
    @if ($showMenuModal)
        <div class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/50"
             wire:keydown.escape.window="closeMenuModal">
            <div class="w-full max-w-lg bg-light-surface-container-lowest rounded-2xl border border-light-outline-variant shadow-xl p-6 flex flex-col gap-4"
                 @click.outside="$wire.closeMenuModal()">

                <div class="flex items-center justify-between">
                    <h2 class="font-headline text-headline-md text-light-on-surface">
                        {{ $editingMenuId ? 'Edit Menu' : 'Tambah Menu Baru' }}
                    </h2>
                    <button type="button" wire:click="closeMenuModal"
                            class="w-8 h-8 rounded-lg hover:bg-light-surface-container flex items-center justify-center text-light-on-surface-variant"
                            aria-label="Tutup modal">
                        <span class="material-symbols-outlined" aria-hidden="true">close</span>
                    </button>
                </div>

                <form wire:submit="saveMenu" class="flex flex-col gap-4">
                    <div class="flex flex-col gap-1">
                        <label class="font-label text-label-sm text-muted-stone" for="menu-name">Nama Menu</label>
                        <input id="menu-name" type="text" wire:model="menuName" required
                               placeholder="Contoh: Es Kopi Susu Gula Aren"
                               class="w-full rounded-lg border border-light-outline-variant bg-light-surface-container-lowest px-3 py-2 font-body text-body-md text-light-on-surface focus:border-light-primary focus:ring-0">
                        @error('menuName') <p class="font-label text-label-sm text-rose-alert-text">{{ $message }}</p> @enderror
                    </div>

                    <div class="grid grid-cols-2 gap-4">
                        <div class="flex flex-col gap-1">
                            <label class="font-label text-label-sm text-muted-stone" for="menu-category">Kategori</label>
                            <select id="menu-category" wire:model="menuCategory"
                                    class="w-full rounded-lg border border-light-outline-variant bg-light-surface-container-lowest px-3 py-2 font-body text-body-md text-light-on-surface focus:border-light-primary focus:ring-0">
                                <option value="Kopi">Kopi</option>
                                <option value="Non-Kopi">Non-Kopi</option>
                                <option value="Snack">Snack</option>
                            </select>
                            @error('menuCategory') <p class="font-label text-label-sm text-rose-alert-text">{{ $message }}</p> @enderror
                        </div>

                        <div class="flex flex-col gap-1">
                            <label class="font-label text-label-sm text-muted-stone" for="menu-price">Harga (Rp)</label>
                            <input id="menu-price" type="number" wire:model="menuPrice" min="1000" step="500" required
                                   class="w-full rounded-lg border border-light-outline-variant bg-light-surface-container-lowest px-3 py-2 font-mono text-body-md text-light-on-surface focus:border-light-primary focus:ring-0">
                            @error('menuPrice') <p class="font-label text-label-sm text-rose-alert-text">{{ $message }}</p> @enderror
                        </div>
                    </div>

                    <label class="inline-flex items-center gap-2.5 cursor-pointer select-none">
                        <input type="checkbox" wire:model="menuAvailable" class="w-5 h-5 rounded border-light-outline-variant text-cta-emerald focus:ring-cta-emerald">
                        <span class="font-label text-label-md text-light-on-surface">Tersedia di Kasir</span>
                    </label>

                    <div class="flex items-center justify-end gap-2 pt-2">
                        <button type="button" wire:click="closeMenuModal"
                                class="min-h-[40px] px-4 rounded-lg border border-light-outline-variant bg-light-surface-container-lowest text-light-on-surface hover:bg-light-surface-container font-label text-label-md transition-colors">
                            Batal
                        </button>
                        <button type="submit"
                                wire:loading.attr="disabled"
                                class="min-h-[40px] px-4 rounded-lg bg-light-primary text-light-on-primary font-label text-label-md hover:opacity-90 transition-opacity disabled:opacity-60">
                            <span wire:loading.remove wire:target="saveMenu">Simpan</span>
                            <span wire:loading wire:target="saveMenu">MENYIMPAN...</span>
                        </button>
                    </div>
                </form>
            </div>
        </div>
    @endif

    <script>
        function dashboardApp(initial) {
            return {
                activeTab: initial.tab || 'ringkasan',
                hourlySales: initial.hourlySales || { labels: [], data: [] },
                chartPayload: initial.chartPayload || { labels: [], predicted: [], actual: [] },
                hourlyChart: null,
                compareChart: null,

                init() {
                    this.$nextTick(() => {
                        this.initHourlyChart();
                        this.initCompareChart();
                    });

                    this.$watch('activeTab', (val) => {
                        this.$nextTick(() => {
                            if (val === 'ringkasan') {
                                if (this.hourlyChart) this.hourlyChart.resize();
                                else this.initHourlyChart();
                            }
                            if (val === 'operasional') {
                                if (this.compareChart) this.compareChart.resize();
                                else this.initCompareChart();
                            }
                        });
                    });
                },

                initHourlyChart() {
                    const canvas = document.getElementById('hourly-sales-chart');
                    if (!canvas || !window.Chart) return;

                    if (this.hourlyChart) {
                        this.hourlyChart.destroy();
                        this.hourlyChart = null;
                    }

                    const labels = (this.hourlySales.labels || []).map((v) => String(v));
                    const data = (this.hourlySales.data || []).map((v) => Number(v) || 0);
                    const peakValue = Math.max(...data, 0);

                    this.hourlyChart = new window.Chart(canvas.getContext('2d'), {
                        type: 'bar',
                        data: {
                            labels,
                            datasets: [{
                                label: 'Cup Terjual',
                                data,
                                backgroundColor: (ctx) => {
                                    const v = ctx.raw ?? 0;
                                    return (peakValue > 0 && v === peakValue) ? '#D97706' : '#047857';
                                },
                                borderRadius: 6,
                                barPercentage: 0.72,
                                categoryPercentage: 0.85,
                            }],
                        },
                        options: {
                            responsive: true,
                            maintainAspectRatio: false,
                            animation: { duration: 0 },
                            plugins: {
                                legend: { display: false },
                                tooltip: {
                                    backgroundColor: '#1C1917',
                                    titleFont: { family: 'Instrument Sans', size: 12, weight: '600' },
                                    bodyFont: { family: 'Red Hat Mono', size: 12 },
                                    padding: 10,
                                    callbacks: {
                                        title: (items) => items[0].label + ' WIB',
                                        label: (ctx) => ctx.parsed.y + ' cup terjual',
                                    },
                                },
                            },
                            scales: {
                                y: {
                                    beginAtZero: true,
                                    ticks: {
                                        color: '#78716C',
                                        font: { family: 'Red Hat Mono', size: 11 },
                                        precision: 0,
                                    },
                                    grid: { color: '#E7E5E4', borderDash: [4, 4] },
                                },
                                x: {
                                    ticks: {
                                        color: '#78716C',
                                        font: { family: 'Red Hat Mono', size: 11 },
                                    },
                                    grid: { display: false },
                                },
                            },
                        },
                    });

                    this.$nextTick(() => this.hourlyChart?.resize());
                },

                initCompareChart() {
                    const canvas = document.getElementById('predicted-vs-actual-chart');
                    if (!canvas || !window.Chart) return;

                    if (this.compareChart) {
                        this.compareChart.destroy();
                        this.compareChart = null;
                    }

                    const labels = (this.chartPayload.labels || []).map((v) => String(v));
                    const predicted = (this.chartPayload.predicted || []).map((v) => Number(v) || 0);
                    const actual = (this.chartPayload.actual || []).map((v) => Number(v) || 0);

                    this.compareChart = new window.Chart(canvas.getContext('2d'), {
                        type: 'bar',
                        data: {
                            labels,
                            datasets: [
                                {
                                    type: 'line',
                                    label: 'Prediksi (menit)',
                                    data: predicted,
                                    borderColor: '#D97706',
                                    backgroundColor: 'rgba(217, 119, 6, 0.1)',
                                    borderWidth: 2,
                                    borderDash: [4, 4],
                                    pointRadius: 3,
                                    pointBackgroundColor: '#D97706',
                                    tension: 0.2,
                                    fill: false,
                                    order: 1,
                                },
                                {
                                    type: 'bar',
                                    label: 'Aktual (menit)',
                                    data: actual,
                                    backgroundColor: '#047857',
                                    borderRadius: 6,
                                    barPercentage: 0.6,
                                    categoryPercentage: 0.8,
                                    order: 2,
                                },
                            ],
                        },
                        options: {
                            responsive: true,
                            maintainAspectRatio: false,
                            animation: { duration: 0 },
                            plugins: {
                                legend: {
                                    display: true,
                                    position: 'bottom',
                                    labels: {
                                        font: { family: 'Instrument Sans', size: 12, weight: '600' },
                                        color: '#1C1917',
                                        usePointStyle: true,
                                    },
                                },
                                tooltip: {
                                    backgroundColor: '#1C1917',
                                    titleFont: { family: 'Instrument Sans', size: 12, weight: '600' },
                                    bodyFont: { family: 'Red Hat Mono', size: 12 },
                                    padding: 10,
                                    callbacks: {
                                        label: (ctx) => ctx.dataset.label + ': ' + ctx.parsed.y.toLocaleString('id-ID') + ' mnt',
                                    },
                                },
                            },
                            scales: {
                                y: {
                                    beginAtZero: true,
                                    ticks: {
                                        color: '#78716C',
                                        font: { family: 'Red Hat Mono', size: 11 },
                                        callback: (v) => v + ' mnt',
                                    },
                                    grid: { color: '#E7E5E4', borderDash: [4, 4] },
                                },
                                x: {
                                    ticks: {
                                        color: '#78716C',
                                        font: { family: 'Red Hat Mono', size: 11 },
                                    },
                                    grid: { display: false },
                                },
                            },
                        },
                    });

                    this.$nextTick(() => this.compareChart?.resize());
                },

                onChartUpdated(detail) {
                    if (!this.compareChart) return;
                    const payload = detail?.payload ?? detail ?? {};
                    const labels = (payload.labels || []).map((v) => String(v));
                    const predicted = (payload.predicted || []).map((v) => Number(v) || 0);
                    const actual = (payload.actual || []).map((v) => Number(v) || 0);

                    if (labels.length) this.compareChart.data.labels = labels;
                    if (predicted.length) this.compareChart.data.datasets[0].data = predicted;
                    if (actual.length) this.compareChart.data.datasets[1].data = actual;
                    this.compareChart.update('none');
                },
            };
        }
    </script>
</div>