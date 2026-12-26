<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->string('queue_number')->index();
            $table->string('customer_name')->nullable();
            $table->string('pager_number')->nullable();
            $table->string('order_channel'); // 'dine_in' | 'takeaway' | 'group_ojol'
            $table->string('traffic_level'); // 'Low' | 'Medium' | 'High'
            $table->string('time_of_day');   // 'Morning' | 'Afternoon' | 'Evening' | 'Night'
            $table->string('weather');       // 'Clear' | 'Rainy'
            $table->unsignedSmallInteger('total_cups');
            $table->unsignedInteger('total_amount');
            $table->string('payment_method'); // 'cash' | 'qris_manual' | 'debit'
            $table->decimal('predicted_prep_min', 5, 1);
            $table->decimal('actual_prep_min', 5, 1)->nullable();
            $table->string('status')->default('preparing'); // 'preparing' | 'ready' | 'completed'
            $table->boolean('is_fallback')->default(false);
            $table->boolean('is_outlier')->default(false);
            $table->timestamp('started_at');
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'started_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('orders');
    }
};
