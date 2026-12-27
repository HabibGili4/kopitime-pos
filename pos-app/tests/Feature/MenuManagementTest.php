<?php

use App\Actions\Menu\SaveMenuAction;
use App\Actions\Menu\ToggleMenuAvailabilityAction;
use App\Models\Menu;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('saves and toggles menu through menu actions', function () {
    $menu = app(SaveMenuAction::class)([
        'name' => 'Menu Action',
        'category' => 'Kopi',
        'price' => 18000,
        'is_available' => true,
    ]);

    expect($menu)->toBeInstanceOf(Menu::class)
        ->and($menu->is_available)->toBeTrue();

    $updated = app(SaveMenuAction::class)([
        'name' => 'Menu Action Updated',
        'category' => 'Snack',
        'price' => 20000,
        'is_available' => true,
    ], $menu->id);

    expect($updated->name)->toBe('Menu Action Updated')
        ->and($updated->price)->toBe(20000);

    app(ToggleMenuAvailabilityAction::class)($menu->id);

    expect($menu->fresh()->is_available)->toBeFalse();
});
