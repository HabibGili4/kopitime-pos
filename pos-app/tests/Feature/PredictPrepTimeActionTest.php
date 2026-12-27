<?php

use App\Actions\Prediction\PredictPrepTimeAction;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

it('clamps extreme ML prediction values to safe bounds', function () {
    Http::fake([
        '*/predict-prep-time' => Http::response([
            'base_prep_time_min' => 999999,
            'model_version' => 'ml_v1',
        ], 200),
    ]);

    $result = app(PredictPrepTimeAction::class)(
        trafficLevel: 'Low',
        timeOfDay: 'Morning',
        weather: 'Clear',
        orderChannel: 'dine_in',
        totalCups: 4,
    );

    expect($result['is_fallback'])->toBeFalse()
        ->and($result['minutes'])->toBe(120.0);
});

it('falls back when ML base minutes are non-positive or model_version is not a string', function () {
    Http::fake([
        '*/predict-prep-time' => Http::sequence()
            ->push(['base_prep_time_min' => -5, 'model_version' => 'ml_v1'], 200)
            ->push(['base_prep_time_min' => 12.0, 'model_version' => ['unexpected']], 200),
    ]);

    $action = app(PredictPrepTimeAction::class);

    $negative = $action('Low', 'Morning', 'Clear', 'dine_in', 4);
    $nonStringVersion = $action('Low', 'Morning', 'Clear', 'dine_in', 4);

    expect($negative)->toBe(['minutes' => 12.0, 'is_fallback' => true])
        ->and($nonStringVersion)->toBe(['minutes' => 12.0, 'is_fallback' => true]);
});

it('logs ML prediction failures before falling back', function () {
    Log::spy();

    Http::fake(function () {
        throw new ConnectionException('ML service down');
    });

    $result = app(PredictPrepTimeAction::class)('Low', 'Morning', 'Clear', 'dine_in', 4);

    expect($result)->toBe(['minutes' => 12.0, 'is_fallback' => true]);

    Log::shouldHaveReceived('warning')
        ->with('ML prediction fallback triggered', ['error' => 'ML service down'])
        ->once();
});
