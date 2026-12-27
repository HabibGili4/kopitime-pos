<?php

namespace App\Actions\Order;

use App\Enums\OrderStatus;
use App\Models\Order;
use Illuminate\Support\Facades\DB;

class MarkOrderPickedUpAction
{
    /**
     * Transisi pesanan dari `ready` → `completed` (diserahkan ke pelanggan).
     */
    public function __invoke(Order $order): Order
    {
        return DB::transaction(function () use ($order) {
            /** @var Order|null $fresh */
            $fresh = Order::where('id', $order->id)->lockForUpdate()->first();

            if (! $fresh || $fresh->status !== OrderStatus::Ready) {
                return $fresh ?? $order;
            }

            $fresh->update([
                'status' => OrderStatus::Completed,
            ]);

            return $fresh;
        });
    }
}
