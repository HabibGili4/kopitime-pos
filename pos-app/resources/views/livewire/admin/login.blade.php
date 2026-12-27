<?php

use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Validate;
use Livewire\Component;

new #[Layout('components.layouts.app')] class extends Component
{
    #[Validate('required|email')]
    public string $email = '';

    #[Validate('required')]
    public string $password = '';

    public bool $remember = false;

    public ?string $error = null;

    public function login(): void
    {
        $this->validate();

        $this->error = null;

        if (! Auth::attempt(['email' => $this->email, 'password' => $this->password], $this->remember)) {
            $this->error = 'Kredensial tidak valid.';

            return;
        }

        session()->regenerate();

        $this->redirect(route('admin.dashboard'), navigate: false);
    }

    public function fillDemo(): void
    {
        abort_unless(app()->environment(['local', 'testing']), 403);

        $this->email = 'admin@kopitime.local';
        $this->password = 'password';
        $this->error = null;
        $this->resetValidation();
    }

    public function render()
    {
        return view('livewire.admin.login');
    }
};
?>

<div class="min-h-screen bg-slate-100 flex flex-col items-center justify-center p-4">

    <div class="w-full max-w-md bg-white rounded-3xl border border-slate-200/80 shadow-sm p-8">

        {{-- Header Identitas --}}
        <x-brand-lockup
            title="KopiTime Manager"
            subtitle="Masuk untuk mengelola operasional shift & menu"
            title-tag="h1"
            wrapper-class="text-center mb-6"
            icon-wrap-class="w-12 h-12 rounded-2xl bg-emerald-800 text-white mx-auto flex items-center justify-center mb-4"
            icon-class="text-[24px]"
            title-class="text-2xl font-extrabold text-slate-900"
            subtitle-class="text-sm text-slate-500 mt-1"
        />

        {{-- Error banner --}}
        @if ($error)
            <div role="alert" class="mb-4 rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-700 font-medium">
                {{ $error }}
            </div>
        @endif

        {{-- Form --}}
        <form wire:submit="login" class="space-y-4">

            <div>
                <label for="email" class="block text-sm font-semibold text-slate-700 mb-1.5">Email</label>
                <input
                    id="email"
                    type="email"
                    wire:model="email"
                    placeholder="admin@kopitime.local"
                    autocomplete="username"
                    required
                    class="w-full px-4 py-3 rounded-xl border border-slate-300 text-sm text-slate-900 placeholder:text-slate-400 focus:border-emerald-700 focus:ring-2 focus:ring-emerald-700/20 focus:outline-none"
                >
                @error('email')
                    <p class="text-xs text-rose-600 mt-1.5 font-medium">{{ $message }}</p>
                @enderror
            </div>

            <div>
                <label for="password" class="block text-sm font-semibold text-slate-700 mb-1.5">Password</label>
                <input
                    id="password"
                    type="password"
                    wire:model="password"
                    placeholder="••••••••"
                    autocomplete="current-password"
                    required
                    class="w-full px-4 py-3 rounded-xl border border-slate-300 text-sm text-slate-900 placeholder:text-slate-400 focus:border-emerald-700 focus:ring-2 focus:ring-emerald-700/20 focus:outline-none"
                >
                @error('password')
                    <p class="text-xs text-rose-600 mt-1.5 font-medium">{{ $message }}</p>
                @enderror
            </div>

            <label class="inline-flex items-center gap-2 cursor-pointer select-none">
                <input type="checkbox" wire:model="remember" class="w-4 h-4 rounded border-slate-300 text-emerald-800 focus:ring-emerald-700/30">
                <span class="text-sm text-slate-600">Ingat saya</span>
            </label>

            <button
                type="submit"
                wire:loading.attr="disabled"
                class="w-full py-3 px-4 bg-emerald-800 hover:bg-emerald-900 text-white font-bold text-sm rounded-xl transition-colors shadow-xs disabled:opacity-60 disabled:cursor-not-allowed"
            >
                <span wire:loading.remove wire:target="login">Masuk</span>
                <span wire:loading wire:target="login">MEMPROSES...</span>
            </button>
        </form>

        {{-- Demo credentials box --}}
        @if (app()->environment(['local', 'testing']))
            <div class="mt-6 pt-5 border-t border-slate-100">
                <div class="bg-slate-50 rounded-xl p-3 flex items-center justify-between gap-3 text-xs text-slate-600">
                    <div class="flex flex-col gap-0.5 min-w-0">
                        <span class="font-semibold text-slate-700">Akun Demo</span>
                        <span class="font-mono truncate">admin@kopitime.local</span>
                    </div>
                    <button
                        type="button"
                        wire:click="fillDemo"
                        class="shrink-0 px-3 py-1.5 rounded-lg bg-white border border-slate-200 text-slate-700 font-semibold text-xs hover:bg-slate-100 transition-colors"
                    >
                        Isi Otomatis
                    </button>
                </div>
            </div>
        @endif
    </div>

    {{-- Navigasi kembali --}}
    <a href="{{ route('pos.index') }}"
       class="mt-6 text-xs font-medium text-slate-500 hover:text-slate-800 transition-colors">
        ← Kembali ke Terminal Kasir (/pos)
    </a>
</div>