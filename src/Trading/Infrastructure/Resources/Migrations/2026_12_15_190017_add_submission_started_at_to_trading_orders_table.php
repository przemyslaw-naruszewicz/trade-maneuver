<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('trading_orders', function (Blueprint $table): void {
            // When Trade Maneuver started submitting the order to the broker; null before that.
            $table->timestampTz('submission_started_at', 6)->nullable();
        });

        // An order submitted before this column existed takes the time from the audit record of its submission start.
        DB::statement(<<<'SQL'
            UPDATE trading_orders
            SET submission_started_at = audit.occurred_at
            FROM trading_audit_records AS audit
            WHERE audit.entity_type = 'order'
              AND audit.entity_id = trading_orders.id::text
              AND audit.action = 'submission_started'
            SQL);
    }

    public function down(): void
    {
        Schema::table('trading_orders', function (Blueprint $table): void {
            $table->dropColumn('submission_started_at');
        });
    }
};
