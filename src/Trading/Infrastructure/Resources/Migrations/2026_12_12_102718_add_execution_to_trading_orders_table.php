<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('trading_orders', function (Blueprint $table): void {
            // The identity the broker gave the order when it accepted it.
            $table->text('broker_order_id')->nullable();
            // The whole units the broker executed, tracked with the execution progress.
            $table->bigInteger('executed_quantity')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('trading_orders', function (Blueprint $table): void {
            $table->dropColumn(['broker_order_id', 'executed_quantity']);
        });
    }
};
