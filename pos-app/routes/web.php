<?php

use Illuminate\Support\Facades\Route;

Route::livewire('/pos', 'pos.cashier-terminal')->name('pos.index');
Route::livewire('/kitchen', 'pos.kitchen-display')->name('pos.kitchen');
Route::livewire('/queue', 'pos.public-queue-board')->name('pos.queue');