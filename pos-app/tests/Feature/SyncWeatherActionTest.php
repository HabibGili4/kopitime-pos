<?php

use App\Actions\Shift\SyncWeatherAction;
use App\Models\ShiftSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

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
