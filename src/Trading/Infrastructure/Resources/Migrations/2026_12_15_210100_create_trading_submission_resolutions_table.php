<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The backoff of each order whose uncertain submission failed to resolve: how many resolutions failed, and when
        // the order's status may be queried next. Orders are never deleted, so the table needs no foreign key, which
        // would also keep tests from truncating the orders on their own.
        Schema::create('trading_submission_resolutions', function (Blueprint $table): void {
            $table->uuid('order_id')->primary();
            $table->integer('failed_resolutions');
            $table->timestampTz('next_query_at', 6);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('trading_submission_resolutions');
    }
};
