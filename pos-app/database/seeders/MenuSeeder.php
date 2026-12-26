<?php

namespace Database\Seeders;

use App\Models\Menu;
use App\Models\ShiftSetting;
use Illuminate\Database\Seeder;

class MenuSeeder extends Seeder
{
    public function run(): void
    {
        ShiftSetting::current();

        $menus = [
            ['name' => 'Kopi Susu Gula Aren', 'category' => 'Kopi', 'price' => 22000, 'is_available' => true],
            ['name' => 'Iced Americano', 'category' => 'Kopi', 'price' => 18000, 'is_available' => true],
            ['name' => 'Caffè Latte', 'category' => 'Kopi', 'price' => 24000, 'is_available' => true],
            ['name' => 'Cappuccino', 'category' => 'Kopi', 'price' => 24000, 'is_available' => true],
            ['name' => 'Caramel Macchiato', 'category' => 'Kopi', 'price' => 28000, 'is_available' => true],
            ['name' => 'V60 Manual Brew', 'category' => 'Kopi', 'price' => 25000, 'is_available' => false],
            ['name' => 'Matcha Latte', 'category' => 'Non-Kopi', 'price' => 25000, 'is_available' => true],
            ['name' => 'Signature Chocolate', 'category' => 'Non-Kopi', 'price' => 24000, 'is_available' => true],
            ['name' => 'Lychee Tea', 'category' => 'Non-Kopi', 'price' => 19000, 'is_available' => true],
            ['name' => 'Lemon Yuzu Sparkle', 'category' => 'Non-Kopi', 'price' => 21000, 'is_available' => true],
            ['name' => 'Butter Croissant', 'category' => 'Snack', 'price' => 20000, 'is_available' => true],
            ['name' => 'Cinnamon Roll', 'category' => 'Snack', 'price' => 22000, 'is_available' => true],
            ['name' => 'French Fries', 'category' => 'Snack', 'price' => 18000, 'is_available' => true],
        ];

        foreach ($menus as $menu) {
            Menu::updateOrCreate(['name' => $menu['name']], $menu);
        }
    }
}
