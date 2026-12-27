<?php

namespace App\Actions\Shift;

use App\Models\ShiftSetting;
use Illuminate\Validation\ValidationException;

class UpdateShiftSettingsAction
{
    public const ALLOWED_WEATHER = ['Clear', 'Rainy'];

    public const ALLOWED_QUEUE_MODES = ['display', 'pager'];

    public function __invoke(
        ?string $weather = null,
        ?int $activeBaristas = null,
        ?string $queueMode = null,
    ): ShiftSetting {
        if ($weather !== null && ! in_array($weather, self::ALLOWED_WEATHER, true)) {
            throw ValidationException::withMessages([
                'weather' => 'Cuaca harus "Clear" atau "Rainy".',
            ]);
        }

        if ($activeBaristas !== null && $activeBaristas < 1) {
            throw ValidationException::withMessages([
                'active_baristas' => 'Jumlah barista aktif minimal 1.',
            ]);
        }

        if ($queueMode !== null && ! in_array($queueMode, self::ALLOWED_QUEUE_MODES, true)) {
            throw ValidationException::withMessages([
                'queue_mode' => 'Mode antrean harus "display" atau "pager".',
            ]);
        }

        $updates = array_filter([
            'weather' => $weather,
            'active_baristas' => $activeBaristas,
            'queue_mode' => $queueMode,
        ], fn ($value) => $value !== null);

        $setting = ShiftSetting::current();

        if ($updates !== []) {
            $setting->update($updates);
        }

        return $setting;
    }
}
