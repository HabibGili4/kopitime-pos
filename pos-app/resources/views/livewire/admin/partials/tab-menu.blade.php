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
