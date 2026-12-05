<?php

declare(strict_types=1);

namespace Tests\Feature\Trading\TradeSignal;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\Trading\TradeSignalMessageBuilder;
use Tests\TestCase;
use TradeManeuver\Trading\Application\TradeSignal\Command\ReceiveTradeSignal\TradeSignalIntakeResult;
use TradeManeuver\Trading\Application\Workflow\TradeSignalIntake\TradeSignalIntakeOrchestrator;

/**
 * The intake sends one command per delivery: a message it cannot route is set aside, and a routed one is received.
 */
final class TradeSignalIntakeOrchestratorTest extends TestCase
{
    use RefreshDatabase;

    private const string RECEIVED_AT = '2026-11-07T09:30:00.250000Z';

    protected function setUp(): void
    {
        parent::setUp();

        config(['trading.analytics_applications' => [['id' => 'demo-analytics', 'rabbitmq_user' => 'demo-analytics']]]);
        $this->travelTo(CarbonImmutable::parse(self::RECEIVED_AT));
    }

    public function test_a_message_from_an_unknown_source_is_set_aside_with_one_audit_record_and_no_trade_signal(): void
    {
        $id = TradeSignalMessageBuilder::idFor('purchase');
        $body = TradeSignalMessageBuilder::aTradeSignal($id, 'demo-unknown')->body();

        $result = $this->app->make(TradeSignalIntakeOrchestrator::class)->receive($body, 'demo-analytics');

        $this->assertSame(TradeSignalIntakeResult::NotProcessable, $result);
        $this->assertDatabaseCount('trading_audit_records', 1);
        $audit = DB::table('trading_audit_records')->sole();
        $this->assertSame('publisher:demo-analytics', $audit->actor);
        $this->assertSame('trade_signal', $audit->entity_type);
        $this->assertSame($id, $audit->entity_id);
        $this->assertSame('set_aside', $audit->action);
        $this->assertSame('2026-11-07 09:30:00.25+00', $audit->occurred_at);
        // jsonb orders object keys by itself, so the comparison ignores key order.
        $this->assertEquals([
            'id' => $id,
            'source' => 'demo-unknown',
            'type' => 'tm.trade-signal.v1',
            'fingerprint' => hash('sha256', $body),
            'publisherIdentity' => 'demo-analytics',
            'reason' => 'The source is not a known analytics application.',
        ], json_decode((string) $audit->values, true));
        $this->assertDatabaseEmpty('trading_trade_signals');
        $this->assertDatabaseEmpty('trading_inbox_entries');
    }
}
