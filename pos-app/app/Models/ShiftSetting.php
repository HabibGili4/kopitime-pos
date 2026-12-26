<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ShiftSetting extends Model
{
    use HasFactory;

    protected $fillable = [
        'weather',
        'active_baristas',
        'queue_mode',
        'weather_synced_at',
    ];

    protected function casts(): array
    {
        return [
            'active_baristas' => 'integer',
            'weather_synced_at' => 'datetime',
        ];
    }

    public static function current(): self
    {
        return self::firstOrCreate(['id' => 1], [
            'weather' => 'Clear',
            'active_baristas' => 1,
            'queue_mode' => 'display',
        ]);
    }
}
