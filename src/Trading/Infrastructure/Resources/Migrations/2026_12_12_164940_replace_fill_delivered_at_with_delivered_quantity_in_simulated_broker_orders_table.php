<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A simulated order can fill in parts, so the simulated broker tracks how much of its executed quantity reached Trade
 * Maneuver instead of whether its one fill did.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('simulated_broker_orders', function (Blueprint $table): void {
            // The executed quantity that reached Trade Maneuver, so a repeated step does not deliver a fill again.
            $table->bigInteger('delivered_quantity')->default(0);
        });
        DB::table('simulated_broker_orders')->whereNotNull('fill_delivered_at')->update(['delivered_quantity' => DB::raw('executed_quantity')]);
        Schema::table('simulated_broker_orders', function (Blueprint $table): void {
            $table->dropColumn('fill_delivered_at');
        });
    }

    public function down(): void
    {
        Schema::table('simulated_broker_orders', function (Blueprint $table): void {
            $table->timestampTz('fill_delivered_at', 6)->nullable();
        });
        DB::table('simulated_broker_orders')->where('delivered_quantity', '>', 0)->update(['fill_delivered_at' => DB::raw('filled_at')]);
        Schema::table('simulated_broker_orders', function (Blueprint $table): void {
            $table->dropColumn('delivered_quantity');
        });
    }
};
