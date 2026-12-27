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
