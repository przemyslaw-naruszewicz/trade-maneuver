<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The simulated broker cancels the remainder of an open order on request and confirms the cancellation to Trade
 * Maneuver at its next step.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('simulated_broker_orders', function (Blueprint $table): void {
            $table->timestampTz('cancelled_at', 6)->nullable();
            // When the confirmation of the cancellation reached Trade Maneuver, so a repeated step does not confirm it again.
            $table->timestampTz('cancellation_delivered_at', 6)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('simulated_broker_orders', function (Blueprint $table): void {
            $table->dropColumn(['cancelled_at', 'cancellation_delivered_at']);
        });
    }
};
