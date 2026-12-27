<?php

use App\Actions\Prediction\PredictPrepTimeAction;
use App\Actions\Shift\SyncWeatherAction;
use App\Models\ShiftSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    Cache::flush();
    ShiftSetting::current();
});

it('sets weather sync backoff after failure and skips subsequent HTTP requests', function () {
    ShiftSetting::current()->update(['weather' => 'Rainy', 'weather_synced_at' => null]);

    Log::spy();

    Http::fake([
        '*open-meteo.com*' => Http::response([], 500),
    ]);

    $action = app(SyncWeatherAction::class);

    $first = $action(force: true);

    expect($first->weather)->toBe('Rainy')
        ->and($first->weather_synced_at)->toBeNull()
        ->and(Cache::has('weather_sync_backoff'))->toBeTrue();

    Log::shouldHaveReceived('warning')
        ->with('Weather sync failed', ['error' => 'HTTP 500'])
        ->once();

    $second = $action(force: true);

    expect($second->weather)->toBe('Rainy')
        ->and($second->weather_synced_at)->toBeNull();

    Http::assertSentCount(1);
});

it('sets weather sync backoff when weather_code response is invalid', function () {
    ShiftSetting::current()->update(['weather' => 'Clear', 'weather_synced_at' => null]);

    Http::fake([
        '*open-meteo.com*' => Http::response(['current' => []], 200),
    ]);

    $setting = app(SyncWeatherAction::class)(force: true);

    expect($setting->weather)->toBe('Clear')
        ->and($setting->weather_synced_at)->toBeNull()
        ->and(Cache::has('weather_sync_backoff'))->toBeTrue();
});

it('logs weather sync exceptions and enables backoff', function () {
    ShiftSetting::current()->update(['weather' => 'Rainy', 'weather_synced_at' => null]);

    Log::spy();

    Http::fake(function () {
        throw new ConnectionException('Weather API timeout');
    });

    $setting = app(SyncWeatherAction::class)(force: true);

    expect($setting->weather)->toBe('Rainy')
        ->and($setting->weather_synced_at)->toBeNull()
        ->and(Cache::has('weather_sync_backoff'))->toBeTrue();

    Log::shouldHaveReceived('warning')
        ->with('Weather sync failed', ['error' => 'Weather API timeout'])
        ->once();
});

it('clears weather sync backoff after a successful sync', function () {
    ShiftSetting::current()->update(['weather' => 'Clear', 'weather_synced_at' => null]);

    Http::fake([
        '*open-meteo.com*' => Http::response(['current' => ['weather_code' => 63]], 200),
    ]);

    $setting = app(SyncWeatherAction::class)(force: true);

    expect($setting->weather)->toBe('Rainy')
        ->and($setting->weather_synced_at)->not->toBeNull()
        ->and(Cache::has('weather_sync_backoff'))->toBeFalse();
});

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

it('blocks fillDemo and hides demo box outside local and testing environments', function () {
    $originalEnv = app()['env'];

    try {
        app()['env'] = 'production';

        Livewire::test('admin.login')
            ->assertOk()
            ->assertDontSee('Akun Demo')
            ->assertDontSee('Isi Otomatis');

        Livewire::test('admin.login')
            ->call('fillDemo')
            ->assertStatus(403)
            ->assertSet('email', '')
            ->assertSet('password', '');
    } finally {
        app()['env'] = $originalEnv;
    }
});

it('allows fillDemo in testing environment', function () {
    Livewire::test('admin.login')
        ->assertSee('Isi Otomatis')
        ->call('fillDemo')
        ->assertSet('email', 'admin@kopitime.local')
        ->assertSet('password', 'password');
});
