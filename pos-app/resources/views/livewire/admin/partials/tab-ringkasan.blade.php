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
