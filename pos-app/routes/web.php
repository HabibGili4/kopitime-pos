<?php

use Illuminate\Support\Facades\Route;

Route::livewire('/pos', 'cashier.cashier-terminal')->name('pos.index');
Route::livewire('/kitchen', 'kitchen.kitchen-display')->name('pos.kitchen');
Route::livewire('/queue', 'queue.public-queue-board')->name('pos.queue');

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
    Route::livewire('/admin/dashboard', 'admin.dashboard')->name('admin.dashboard');
    Route::livewire('/admin/menus', 'admin.menus')->name('admin.menus');
});
