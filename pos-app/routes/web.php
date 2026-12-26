<?php

use Illuminate\Support\Facades\Route;

Route::redirect('/', '/pos');

Route::livewire('/pos', 'pos.cashier-terminal')->name('pos.index');
Route::livewire('/kitchen', 'pos.kitchen-display')->name('pos.kitchen');