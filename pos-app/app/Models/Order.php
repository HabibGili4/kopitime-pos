<?php

namespace App\Models;

use App\Enums\OrderChannel;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Order extends Model
{
    use HasFactory;

    protected $fillable = [
        'queue_number',
        'customer_name',
        'pager_number',
        'order_channel',
        'traffic_level',
        'time_of_day',
        'weather',
        'total_cups',
        'total_amount',
        'payment_method',
        'predicted_prep_min',
        'actual_prep_min',
        'status',
        'is_fallback',
        'is_outlier',
        'started_at',
        'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'order_channel' => OrderChannel::class,
            'status' => OrderStatus::class,
            'payment_method' => PaymentMethod::class,
            'total_cups' => 'integer',
            'total_amount' => 'integer',
            'predicted_prep_min' => 'decimal:1',
            'actual_prep_min' => 'decimal:1',
            'is_fallback' => 'boolean',
            'is_outlier' => 'boolean',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }
}
