<?php

namespace App\Actions\Menu;

use App\Models\Menu;

class ToggleMenuAvailabilityAction
{
    public function __invoke(int $menuId): Menu
    {
        $menu = Menu::findOrFail($menuId);
        $menu->update(['is_available' => ! $menu->is_available]);

        return $menu;
    }
}
