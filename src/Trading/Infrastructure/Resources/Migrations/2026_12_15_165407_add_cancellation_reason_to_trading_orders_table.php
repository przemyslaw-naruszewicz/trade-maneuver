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
            // Why Trade Maneuver asked the broker to cancel the order, kept once the order ends.
            $table->string('cancellation_reason')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('trading_orders', function (Blueprint $table): void {
            $table->dropColumn('cancellation_reason');
        });
    }
};
