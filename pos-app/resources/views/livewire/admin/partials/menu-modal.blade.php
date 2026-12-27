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
