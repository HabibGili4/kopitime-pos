<?php

namespace App\Actions\Menu;

use App\Models\Menu;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SaveMenuAction
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public static function rules(?int $menuId = null): array
    {
        $nameRule = Rule::unique('menus', 'name');

        if ($menuId !== null) {
            $nameRule->ignore($menuId);
        }

        return [
            'name' => ['required', 'string', 'max:120', $nameRule],
            'category' => ['required', Rule::in(['Kopi', 'Non-Kopi', 'Snack'])],
            'price' => ['required', 'integer', 'min:1000'],
            'is_available' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @param  array{name:string, category:string, price:int|string, is_available?:bool}  $data
     */
    public function __invoke(array $data, ?int $menuId = null): Menu
    {
        $validator = Validator::make($data, self::rules($menuId));

        if ($validator->fails()) {
            throw new ValidationException($validator);
        }

        $validated = $validator->validated();

        $attributes = [
            'name' => $validated['name'],
            'category' => $validated['category'],
            'price' => (int) $validated['price'],
            'is_available' => (bool) ($validated['is_available'] ?? true),
        ];

        if ($menuId !== null) {
            $menu = Menu::findOrFail($menuId);
            $menu->update($attributes);

            return $menu;
        }

        return Menu::create($attributes);
    }
}
