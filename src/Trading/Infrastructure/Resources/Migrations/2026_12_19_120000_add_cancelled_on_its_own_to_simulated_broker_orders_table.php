<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The simulated broker tells a cancellation it made on its own from one Trade Maneuver requested, so that it reports
 * each through its own command.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('simulated_broker_orders', function (Blueprint $table): void {
            $table->boolean('cancelled_on_its_own')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('simulated_broker_orders', function (Blueprint $table): void {
            $table->dropColumn('cancelled_on_its_own');
        });
    }
};
