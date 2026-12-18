<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The simulated broker fills an order whose submission response it lost only after a status query has found it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('simulated_broker_orders', function (Blueprint $table): void {
            $table->timestampTz('found_by_status_query_at', 6)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('simulated_broker_orders', function (Blueprint $table): void {
            $table->dropColumn('found_by_status_query_at');
        });
    }
};
