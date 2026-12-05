<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * The read side of the investment configuration (ADR-0004). PostgreSQL would write through a view of one table, so
     * a trigger refuses every insert, update, and delete through it with an error; a view cannot be truncated.
     * migrate:fresh drops views and tables but keeps functions, so the function is replaced rather than created.
     */
    public function up(): void
    {
        DB::statement('CREATE VIEW trading_investment_configuration_overview AS SELECT id, reference, currency, brokerage_account,'
            .' order_amount, limit_price_tolerance, authorized_analytics_applications, version FROM trading_investment_configurations');
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION trading_refuse_read_model_write() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                RAISE EXCEPTION 'The read model % refuses writes.', TG_TABLE_NAME;
            END;
            $$
            SQL);
        DB::statement('CREATE TRIGGER trading_investment_configuration_overview_refuses_writes'
            .' INSTEAD OF INSERT OR UPDATE OR DELETE ON trading_investment_configuration_overview'
            .' FOR EACH ROW EXECUTE FUNCTION trading_refuse_read_model_write()');
    }

    public function down(): void
    {
        DB::statement('DROP VIEW IF EXISTS trading_investment_configuration_overview');
        DB::statement('DROP FUNCTION IF EXISTS trading_refuse_read_model_write()');
    }
};
