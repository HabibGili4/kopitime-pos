<?php

namespace App\Actions;

use App\Models\ShiftSetting;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

class SyncWeatherAction
{
    public function __invoke(bool $force = false): ShiftSetting
    {
        $setting = ShiftSetting::current();

        if (! $force && $setting->weather_synced_at?->gt(now('Asia/Jakarta')->subMinutes(30))) {
            return $setting;
        }

        $lock = Cache::lock('sync-weather', 10);

        if (! $lock->get()) {
            return $setting->fresh();
        }

        try {
            $setting->refresh();

            if (! $force && $setting->weather_synced_at?->gt(now('Asia/Jakarta')->subMinutes(30))) {
                return $setting;
            }

            $response = Http::timeout(2)
                ->connectTimeout(1)
                ->get(config('services.weather.base_url'), [
                    'latitude' => config('services.weather.latitude'),
                    'longitude' => config('services.weather.longitude'),
                    'current' => 'weather_code',
                ]);

            if ($response->successful() && is_numeric($response->json('current.weather_code'))) {
                $wmoCode = (int) $response->json('current.weather_code');
                $weather = ($wmoCode >= 51 && $wmoCode <= 99) ? 'Rainy' : 'Clear';

                $setting->update([
                    'weather' => $weather,
                    'weather_synced_at' => now('Asia/Jakarta'),
                ]);
            }
        } catch (Throwable) {
            // Pertahankan nilai weather terakhir tanpa menghambat operasional kasir
        } finally {
            $lock->release();
        }

        return $setting->fresh();
    }
}
