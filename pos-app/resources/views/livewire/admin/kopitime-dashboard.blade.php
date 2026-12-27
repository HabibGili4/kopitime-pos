<?php

use App\Actions\Menu\SaveMenuAction;
use App\Actions\Menu\ToggleMenuAvailabilityAction;
use App\Actions\Order\CompleteOrderPreparationAction;
use App\Actions\Order\MarkOrderPickedUpAction;
use App\Actions\Shift\UpdateShiftSettingsAction;
use App\Enums\OrderChannel;
use App\Enums\OrderStatus;
use App\Models\Menu;
use App\Models\Order;
use App\Models\ShiftSetting;
use Illuminate\Validation\ValidationException;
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
        app(ToggleMenuAvailabilityAction::class)($menuId);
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

        try {
            app(SaveMenuAction::class)([
                'name' => $this->menuName,
                'category' => $this->menuCategory,
                'price' => $this->menuPrice,
                'is_available' => $this->menuAvailable,
            ], $this->editingMenuId);
        } catch (ValidationException) {
            $fieldMap = [
                'name' => 'menuName',
                'category' => 'menuCategory',
                'price' => 'menuPrice',
                'is_available' => 'menuAvailable',
            ];

            $rules = [];
            foreach (SaveMenuAction::rules($this->editingMenuId) as $field => $fieldRules) {
                $rules[$fieldMap[$field] ?? $field] = $fieldRules;
            }

            $this->validate($rules);

            return;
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
            <x-brand-lockup
                title="KopiTime Manager"
                title-tag="span"
                wrapper-class="flex items-center gap-2.5"
                icon-wrap-class="w-8 h-8 rounded-lg bg-emerald-800 text-white flex items-center justify-center"
                title-class="text-lg font-extrabold text-slate-900"
            />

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
        @include('livewire.admin.partials.tab-ringkasan')

        {{-- ═══════════════════════════════════════════════════════════════
             TAB 2: OPERASIONAL & AKURASI PREDIKSI
             ═══════════════════════════════════════════════════════════════ --}}
        @include('livewire.admin.partials.tab-operasional')

        {{-- ═══════════════════════════════════════════════════════════════
             TAB 3: MANAJEMEN MENU & STOK
             ═══════════════════════════════════════════════════════════════ --}}
        @include('livewire.admin.partials.tab-menu')
    </main>

    {{-- ═══════════════════════════════════════════════════════════════
         MODAL: MENU FORM (Tambah / Edit) — Blade @if
         ═══════════════════════════════════════════════════════════════ --}}
    @include('livewire.admin.partials.menu-modal')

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