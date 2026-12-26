<?php

namespace App\Actions;

use Illuminate\Support\Facades\Http;
use Throwable;

class PredictPrepTimeAction
{
    /**
     * @return array{minutes: float, is_fallback: bool}
     */
    public function __invoke(
        string $trafficLevel,
        string $timeOfDay,
        string $weather,
        string $orderChannel,
        int $totalCups,
    ): array {
        try {
            $response = Http::timeout(0.5)
                ->connectTimeout(0.3)
                ->acceptJson()
                ->post(rtrim(config('services.ml_service.url'), '/') . '/predict-prep-time', [
                    'traffic_level' => $trafficLevel,
                    'time_of_day' => $timeOfDay,
                    'weather' => $weather,
                    'order_channel' => $orderChannel,
                ]);

            if ($response->successful()) {
                $data = $response->json();
                $modelVersion = $data['model_version'] ?? 'stub_v0';
                $baseMinutes = $data['base_prep_time_min'] ?? null;

                if ($modelVersion !== 'stub_v0' && is_numeric($baseMinutes)) {
                    $finalMinutes = round((float) $baseMinutes + (max(0, $totalCups - 2) * 1.5), 1);

                    return [
                        'minutes' => max(1.0, $finalMinutes),
                        'is_fallback' => false,
                    ];
                }
            }
        } catch (Throwable) {
            // Fallback ke rumus deterministik saat FastAPI timeout atau tidak aktif
        }

        return [
            'minutes' => round(max(1, $totalCups) * 3.0, 1),
            'is_fallback' => true,
        ];
    }
}
