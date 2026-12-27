<?php

use App\Actions\Menu\SaveMenuAction;
use App\Actions\Menu\ToggleMenuAvailabilityAction;
use App\Models\Menu;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Component;

new #[Layout('components.layouts.app')] class extends Component
{
    public string $menuFilter = 'all';  // all | Kopi | Non-Kopi | Snack

    public bool $showMenuModal = false;
    public ?int $editingMenuId = null;
    public string $menuName = '';
    public string $menuCategory = 'Kopi';
    public int|string $menuPrice = '';
    public bool $menuAvailable = true;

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

    public function setMenuFilter(string $filter): void
    {
        $this->menuFilter = $filter;
        unset($this->menus);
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

    public function formatRupiah(int $value): string
    {
        return 'Rp ' . number_format($value, 0, ',', '.');
    }

    public function render()
    {
        return view('livewire.admin.menus');
    }
};
?>

<div class="min-h-screen flex flex-col bg-light-background">
    <header class="shrink-0 bg-white border-b border-slate-200">
        <div class="flex items-center justify-between h-16 px-6">
            <x-brand-lockup
                title="KopiTime Manager"
                title-tag="span"
                wrapper-class="flex items-center gap-2.5"
                icon-wrap-class="w-8 h-8 rounded-lg bg-emerald-800 text-white flex items-center justify-center"
                title-class="text-lg font-extrabold text-slate-900"
            />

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

        <nav aria-label="Navigasi Manajer" class="flex items-center gap-6 px-6 border-t border-slate-100">
            <a href="{{ route('admin.dashboard') }}"
               class="py-3 text-sm font-medium border-b-2 -mb-px transition-colors border-transparent text-slate-500 hover:text-slate-800">
                Dashboard
            </a>
            <a href="{{ route('admin.menus') }}" aria-current="page"
               class="py-3 text-sm font-medium border-b-2 -mb-px transition-colors border-emerald-800 text-emerald-800">
                Manajemen Menu
            </a>
        </nav>
    </header>

    <main class="p-6 flex flex-col gap-4 max-w-[1280px] w-full mx-auto">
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
    </main>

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
</div>
