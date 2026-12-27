<?php

namespace App\Actions\Shift;

use App\Models\ShiftSetting;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class SyncWeatherAction
{
    public function __invoke(bool $force = false): ShiftSetting
    {
        $setting = ShiftSetting::current();

        if (Cache::has('weather_sync_backoff')) {
            return $setting;
        }

        if (! $force && $setting->weather_synced_at?->gt(now('Asia/Jakarta')->subMinutes(30))) {
            return $setting;
        }

        $lock = Cache::lock('sync-weather', 10);

        if (! $lock->get()) {
            return $setting->fresh() ?? $setting;
        }

        try {
            $setting->refresh();

            if (Cache::has('weather_sync_backoff')) {
                return $setting;
            }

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

            if (! $response->successful()) {
                $this->recordFailure('HTTP '.$response->status());

                return $setting->fresh() ?? $setting;
            }

            $weatherCode = $response->json('current.weather_code');

            if (! is_numeric($weatherCode)) {
                $this->recordFailure('Invalid weather_code response');

                return $setting->fresh() ?? $setting;
            }

            $wmoCode = (int) $weatherCode;
            $weather = ($wmoCode >= 51 && $wmoCode <= 99) ? 'Rainy' : 'Clear';

            $setting->update([
                'weather' => $weather,
                'weather_synced_at' => now('Asia/Jakarta'),
            ]);

            Cache::forget('weather_sync_backoff');
        } catch (Throwable $e) {
            $this->recordFailure($e->getMessage());
        } finally {
            $lock->release();
        }

        return $setting->fresh() ?? $setting;
    }

    private function recordFailure(string $error): void
    {
        Log::warning('Weather sync failed', ['error' => $error]);
        Cache::put('weather_sync_backoff', true, now()->addMinutes(5));
    }
}
