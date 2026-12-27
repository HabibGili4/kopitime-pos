<?php

namespace App\Actions\Prediction;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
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
        $baseUrl = config('services.ml_service.url');

        if (is_string($baseUrl) && trim($baseUrl) !== '') {
            try {
                $response = Http::timeout(0.5)
                    ->connectTimeout(0.3)
                    ->acceptJson()
                    ->post(rtrim($baseUrl, '/').'/predict-prep-time', [
                        'traffic_level' => $trafficLevel,
                        'time_of_day' => $timeOfDay,
                        'weather' => $weather,
                        'order_channel' => $orderChannel,
                    ]);

                if ($response->successful()) {
                    $data = $response->json();

                    if (is_array($data)) {
                        $rawModelVersion = $data['model_version'] ?? 'stub_v0';
                        $modelVersion = is_string($rawModelVersion) ? $rawModelVersion : 'stub_v0';
                        $baseMinutes = $data['base_prep_time_min'] ?? null;

                        if (
                            $modelVersion !== 'stub_v0'
                            && is_numeric($baseMinutes)
                            && is_finite((float) $baseMinutes)
                            && (float) $baseMinutes > 0
                        ) {
                            $clampedBase = min(120.0, max(1.0, (float) $baseMinutes));
                            $finalMinutes = round($clampedBase + (max(0, $totalCups - 2) * 1.5), 1);

                            return [
                                'minutes' => min(120.0, max(1.0, $finalMinutes)),
                                'is_fallback' => false,
                            ];
                        }
                    }
                }
            } catch (Throwable $e) {
                Log::warning('ML prediction fallback triggered', ['error' => $e->getMessage()]);
            }
        }

        return [
            'minutes' => round(max(1, $totalCups) * 3.0, 1),
            'is_fallback' => true,
        ];
    }
}
