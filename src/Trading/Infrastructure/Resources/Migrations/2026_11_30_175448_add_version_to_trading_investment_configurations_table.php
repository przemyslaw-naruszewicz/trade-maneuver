<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('trading_investment_configurations', function (Blueprint $table): void {
            // The optimistic version check of the operator's edits: each save increments it.
            $table->bigInteger('version')->default(1);
        });
    }

    public function down(): void
    {
        Schema::table('trading_investment_configurations', function (Blueprint $table): void {
            $table->dropColumn('version');
        });
    }
};
