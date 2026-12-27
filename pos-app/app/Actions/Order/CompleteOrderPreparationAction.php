<?php

namespace App\Actions\Order;

use App\Enums\OrderStatus;
use App\Models\Order;
use Illuminate\Support\Facades\DB;

class CompleteOrderPreparationAction
{
    private const OUTLIER_THRESHOLD_MINUTES = 60;

    public function __invoke(Order $order, bool $forceOutlier = false): Order
    {
        return DB::transaction(function () use ($order, $forceOutlier) {
            /** @var Order|null $fresh */
            $fresh = Order::where('id', $order->id)->lockForUpdate()->first();

            if (! $fresh || $fresh->status !== OrderStatus::Preparing) {
                return $fresh ?? $order;
            }

            $now = now();
            $actualMinutes = $fresh->started_at
                ? $fresh->started_at->diffInMinutes($now, true)
                : 0;

            $fresh->update([
                'status' => OrderStatus::Ready,
                'actual_prep_min' => round($actualMinutes, 1),
                'is_outlier' => $forceOutlier || $actualMinutes > self::OUTLIER_THRESHOLD_MINUTES,
                'completed_at' => $now,
            ]);

            return $fresh;
        });
    }
}
