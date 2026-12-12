<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The state of the simulated broker. It has no foreign keys to Trading tables, and Trading never queries it, so the
 * simulated broker can move to a separate service.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('simulated_broker_orders', function (Blueprint $table): void {
            $table->uuid('broker_order_id')->primary();
            // One simulated order per client order identity, however often it is submitted.
            $table->text('client_order_id')->unique();
            $table->text('brokerage_account');
            $table->text('instrument_symbol');
            $table->text('instrument_exchange');
            $table->text('direction');
            $table->bigInteger('quantity');
            $table->decimal('limit_price', 19, 2);
            $table->char('currency', 3);
            // The scripted behavior of the instrument in the catalogue; an order without one stays open.
            $table->text('behavior')->nullable();
            $table->text('status');
            $table->bigInteger('executed_quantity')->default(0);
            $table->decimal('fill_price', 19, 2)->nullable();
            $table->timestampTz('accepted_at', 6);
            $table->timestampTz('filled_at', 6)->nullable();
            // Set once the fill reached Trade Maneuver, so a repeated step does not deliver it again.
            $table->timestampTz('fill_delivered_at', 6)->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('simulated_broker_orders');
    }
};
