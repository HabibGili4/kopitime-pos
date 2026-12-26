<?php

use Illuminate\Support\Facades\Route;

Route::livewire('/pos', 'pos.cashier-terminal')->name('pos.index');
Route::livewire('/kitchen', 'pos.kitchen-display')->name('pos.kitchen');
Route::livewire('/queue', 'pos.public-queue-board')->name('pos.queue');

// ─── Auth Admin ───
Route::livewire('/login', 'admin.login')->name('login');
Route::post('/logout', function () {
    auth()->logout();
    request()->session()->invalidate();
    request()->session()->regenerateToken();

    return redirect()->route('login');
})->name('logout');

// ─── Admin (protected) ───
Route::middleware('auth')->group(function () {
    Route::livewire('/admin/kopitime', 'admin.kopitime-dashboard')->name('admin.kopitime');
    Route::redirect('/admin/menus', '/admin/kopitime?tab=menus')->name('admin.menus');
});