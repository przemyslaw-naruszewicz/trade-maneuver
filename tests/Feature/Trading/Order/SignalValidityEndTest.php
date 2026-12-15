<?php

declare(strict_types=1);

namespace Tests\Feature\Trading\Order;

use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\Feature\Trading\Operator\Support\OperatorAccounts;
use Tests\Feature\Trading\Order\Support\ConcurrentLapseHandler;
use Tests\Feature\Trading\Order\Support\OrderDecisions;
use Tests\Feature\Trading\Order\Support\OrdersAwaitingApproval;
use Tests\Support\Trading\DeterministicBrokerGateway;
use Tests\Support\Trading\DeterministicTradingSessionCalendar;
use Tests\TestCase;
use Throwable;
use TradeManeuver\Trading\Application\Port\BrokerGatewayInterface;
use TradeManeuver\Trading\Application\Port\CommandBusInterface;
use TradeManeuver\Trading\Application\Port\Exception\BrokerUnavailableException;
use TradeManeuver\Trading\Application\Port\TradingSessionCalendarInterface;
use TradeManeuver\Trading\Application\Workflow\OrderSubmission\OrderSubmissionOrchestrator;
use TradeManeuver\Trading\Domain\Order\Event\OrderLapsed;
use TradeManeuver\Trading\Domain\Order\ValueObject\OrderId;
use TradeManeuver\Trading\Infrastructure\Messaging\Jobs\RecordSignalOutcomeJob;
use TradeManeuver\Trading\Infrastructure\Messaging\LaravelDomainEventBus;

/**
 * The scheduled time event "signal validity ends" against PostgreSQL, with the deterministic broker gateway in place of
 * the broker and the deterministic trading session calendar, which has DEMO open. Each order's signal validity ends at
 * 2026-11-10T16:00:00Z. The order of the trade signal for DEMO_A with the reference price 51.00 EUR has the limit price
 * 52.02 EUR and the quantity 19 under the settings 1000.00 EUR and 2 %.
 */
final class SignalValidityEndTest extends TestCase
{
    use OperatorAccounts;
    use OrderDecisions;
    use OrdersAwaitingApproval;
    use RefreshDatabase;

    private const string VALID_UNTIL = '2026-11-10T16:00:00Z';

    private DeterministicBrokerGateway $brokerGateway;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-11-09T11:00:00Z'));
        $this->brokerGateway = new DeterministicBrokerGateway;
        $this->app->instance(BrokerGatewayInterface::class, $this->brokerGateway);
        $this->app->instance(TradingSessionCalendarInterface::class, new DeterministicTradingSessionCalendar);
        $this->createEnrolledOperator();
        $this->addTheInvestmentConfiguration();
    }

    public function test_a_failed_cancellation_request_leaves_the_order_cancelling_and_the_cancellation_completes_after_a_retry(): void
    {
        $orderId = $this->openOrderOf('DEMO_A');
        $this->travelTo(CarbonImmutable::parse(self::VALID_UNTIL));
        $this->brokerGateway->timeOutNextCancellations(1);
        $log = Log::spy();

        $this->signalValidityEnds();

        $this->assertSame('cancelling', $this->statusOf($orderId));
        $this->assertSame(['tm-'.$orderId], $this->cancellationRequests(), 'The cancellation was expected to be requested once.');
        $this->assertSame(0, $this->recordingJobs(), 'A cancelling order has no signal outcome yet.');
        $log->shouldHaveReceived('error')->withArgs(fn (string $message, array $context): bool => $message === 'The broker did not confirm the request to cancel an order. The order stays cancelling, and the next run of the time event "signal validity ends" requests its cancellation again.'
            && $context['orderId'] === $orderId
            && $context['clientOrderId'] === 'tm-'.$orderId
            && $context['exception'] instanceof BrokerUnavailableException)->once();
        $this->brokerGateway->confirmCancellations($this->app->make(CommandBusInterface::class));
        $this->assertSame('cancelling', $this->statusOf($orderId), 'Trade Maneuver was expected not to assume a cancellation the broker did not confirm.');

        $this->travelTo(CarbonImmutable::parse('2026-11-10T16:01:00Z'));
        $this->signalValidityEnds();
        $this->brokerGateway->confirmCancellations($this->app->make(CommandBusInterface::class));

        $this->assertSame(['tm-'.$orderId, 'tm-'.$orderId], $this->cancellationRequests(), 'The cancellation was expected to be requested again.');
        $order = DB::table('trading_orders')->where('id', $orderId)->sole();
        $this->assertSame('expired', $order->status);
        $this->assertSame(0, $order->executed_quantity);
        $this->assertSame('2026-11-10 16:01:00+00', $order->ended_at);
        $this->assertSame(1, $this->recordingJobs(), 'The expiry was expected to queue the recording of the signal outcome once.');
    }

    public function test_running_the_time_event_twice_produces_one_signal_outcome_for_each_order(): void
    {
        $this->addOrder('DEMO_B', self::VALID_UNTIL, '35.00');
        $lapsingOrderId = $this->orderIdOf('DEMO_B');
        $expiringOrderId = $this->openOrderOf('DEMO_A');
        $this->travelTo(CarbonImmutable::parse(self::VALID_UNTIL));

        $this->signalValidityEnds();
        $this->signalValidityEnds();
        $this->brokerGateway->confirmCancellations($this->app->make(CommandBusInterface::class));
        $this->brokerGateway->confirmCancellations($this->app->make(CommandBusInterface::class));
        $this->assertSame(2, $this->recordingJobs(), 'The lapse and the expiry were expected to queue the recording of their signal outcomes once each.');
        $this->recordQueuedSignalOutcomes();

        $this->assertSame(['lapsed', 'expired'], [$this->statusOf($lapsingOrderId), $this->statusOf($expiringOrderId)]);
        $this->assertSame(['SignalDeclined', 'OrderExpired'], DB::table('trading_outbox_messages')->orderBy('id')->pluck('payload')->map(
            fn (string $payload): string => json_decode($payload, true, 512, JSON_THROW_ON_ERROR)['outcome'],
        )->all(), 'Each order was expected to give its trade signal one signal outcome.');
        $this->assertSame(1, DB::table('trading_audit_records')->where('entity_id', $lapsingOrderId)->where('action', 'lapsed')->count());
        $this->assertSame(1, DB::table('trading_audit_records')->where('entity_id', $expiringOrderId)->where('action', 'cancellation_started')->count());
        $this->assertSame(1, DB::table('trading_audit_records')->where('entity_id', $expiringOrderId)->where('action', 'expired')->count());
    }

    public function test_when_another_operation_changes_an_order_at_the_same_time_the_time_event_leaves_it_to_the_next_run_and_ends_the_other_orders(): void
    {
        $this->addOrder('DEMO_A', self::VALID_UNTIL, '51.00');
        $this->addOrder('DEMO_B', self::VALID_UNTIL, '35.00');
        $changedConcurrently = $this->orderIdOf('DEMO_A');
        ConcurrentLapseHandler::$orderId = $changedConcurrently;
        $this->app->make(LaravelDomainEventBus::class)->listen(OrderLapsed::class, ConcurrentLapseHandler::class);
        $this->travelTo(CarbonImmutable::parse(self::VALID_UNTIL));
        $log = Log::spy();

        $failure = null;
        try {
            $this->signalValidityEnds();
        } catch (Throwable $thrown) {
            $failure = $thrown;
        } finally {
            ConcurrentLapseHandler::$orderId = null;
        }

        $this->assertNull($failure, 'The time event was expected to leave the order to the next run and go on.');
        $this->assertSame(['DEMO_A' => 'awaiting_approval', 'DEMO_B' => 'lapsed'], DB::table('trading_orders')->orderBy('instrument_symbol')->pluck('status', 'instrument_symbol')->all());
        $log->shouldHaveReceived('info')->withArgs(fn (string $message, array $context): bool => $message === 'Another operation changed the order at the same time, so the next run of the time event "signal validity ends" handles it.'
            && $context === ['orderId' => $changedConcurrently])->once();

        $this->signalValidityEnds();

        $this->assertSame('lapsed', $this->statusOf($changedConcurrently), 'The next run was expected to lapse the order.');
    }

    public function test_the_logs_and_audit_records_of_a_lapsed_and_an_expired_order_carry_their_identifiers(): void
    {
        $this->addOrder('DEMO_B', self::VALID_UNTIL, '35.00');
        $lapsingOrderId = $this->orderIdOf('DEMO_B');
        $lapsingSignalId = $this->tradeSignalIdOf($lapsingOrderId);
        $expiringOrderId = $this->openOrderOf('DEMO_A');
        $expiringSignalId = $this->tradeSignalIdOf($expiringOrderId);
        $this->brokerGateway->fillInParts('DEMO_A', 5);
        $this->brokerGateway->deliverFills($this->app->make(CommandBusInterface::class));
        $this->travelTo(CarbonImmutable::parse(self::VALID_UNTIL));
        $log = Log::spy();

        $this->signalValidityEnds();
        $this->brokerGateway->confirmCancellations($this->app->make(CommandBusInterface::class));

        $chain = ['tradeSignalId' => $expiringSignalId, 'clientOrderId' => 'tm-'.$expiringOrderId, 'brokerOrderId' => 'DEMO-BROKER-ORDER-1'];
        $this->assertSame([
            ['lapsed', 'trade-maneuver', '2026-11-10 16:00:00+00', self::sortedByKey(['tradeSignalId' => $lapsingSignalId, 'previousStatus' => 'awaiting_approval'])],
        ], $this->auditRecordsOf($lapsingOrderId, ['lapsed']));
        $this->assertSame([
            ['cancellation_started', 'trade-maneuver', '2026-11-10 16:00:00+00', self::sortedByKey([...$chain, 'reason' => 'end_of_signal_validity'])],
            ['expired', 'trade-maneuver', '2026-11-10 16:00:00+00', self::sortedByKey([...$chain, 'executedQuantity' => '5'])],
        ], $this->auditRecordsOf($expiringOrderId, ['cancellation_started', 'expired']));
        $logChain = ['signalId' => $expiringSignalId, 'orderId' => $expiringOrderId, 'clientOrderId' => 'tm-'.$expiringOrderId, 'brokerOrderId' => 'DEMO-BROKER-ORDER-1'];
        $log->shouldHaveReceived('info', ['The signal validity of an order not yet submitted ended, so the order lapsed.', ['signalId' => $lapsingSignalId, 'orderId' => $lapsingOrderId, 'previousStatus' => 'awaiting_approval']])->once();
        $log->shouldHaveReceived('info', ['The cancellation of an open order started.', [...$logChain, 'reason' => 'end_of_signal_validity']])->once();
        $log->shouldHaveReceived('info', ['An order expired.', [...$logChain, 'executedQuantity' => 5]])->once();
    }

    /**
     * @param  list<string>  $actions
     * @return list<array{string, string, string, array<string, mixed>}> the action, actor, time, and values of each audit record of the order, in order
     */
    private function auditRecordsOf(string $orderId, array $actions): array
    {
        $records = [];
        foreach (DB::table('trading_audit_records')->where('entity_type', 'order')->where('entity_id', $orderId)->whereIn('action', $actions)->orderBy('id')->get() as $audit) {
            /** @var array<string, mixed> $values */
            $values = json_decode((string) $audit->values, true, 512, JSON_THROW_ON_ERROR);
            $records[] = [(string) $audit->action, (string) $audit->actor, (string) $audit->occurred_at, self::sortedByKey($values)];
        }

        return $records;
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private static function sortedByKey(array $values): array
    {
        ksort($values);

        return $values;
    }

    private function tradeSignalIdOf(string $orderId): string
    {
        return (string) DB::table('trading_orders')->where('id', $orderId)->value('trade_signal_id');
    }

    /**
     * Adds the order of a trade signal for the instrument with the reference price 51.00 EUR, approves it, and submits
     * it to the broker, which accepts it.
     */
    private function openOrderOf(string $symbol): string
    {
        $this->addOrder($symbol, self::VALID_UNTIL, '51.00');
        $orderId = $this->orderIdOf($symbol);
        $this->approveOrderOf($symbol);
        $this->app->make(OrderSubmissionOrchestrator::class)->submit(new OrderId($orderId));
        DB::table('jobs')->delete();
        $this->assertSame('open', $this->statusOf($orderId));

        return $orderId;
    }

    /**
     * Runs the scheduled time event "signal validity ends" as the scheduler does.
     */
    private function signalValidityEnds(): void
    {
        foreach ($this->app->make(Schedule::class)->events() as $event) {
            if ($event->description === 'trading:signal-validity-ends') {
                $event->run($this->app);

                return;
            }
        }
        $this->fail('The time event "signal validity ends" was expected in the schedule.');
    }

    private function recordQueuedSignalOutcomes(): void
    {
        foreach (DB::table('jobs')->orderBy('id')->pluck('payload') as $payload) {
            $job = unserialize(json_decode((string) $payload, true, 512, JSON_THROW_ON_ERROR)['data']['command']);
            if ($job instanceof RecordSignalOutcomeJob) {
                $job->handle($this->app->make(CommandBusInterface::class));
            }
        }
    }

    private function recordingJobs(): int
    {
        return DB::table('jobs')->where('payload', 'like', '%RecordSignalOutcomeJob%')->count();
    }

    private function statusOf(string $orderId): string
    {
        return (string) DB::table('trading_orders')->where('id', $orderId)->value('status');
    }

    /**
     * @return list<string> the client order identities of the cancellation requests the broker received, in order
     */
    private function cancellationRequests(): array
    {
        $requests = [];
        foreach ($this->brokerGateway->cancellationRequests() as $clientOrderId) {
            $requests[] = $clientOrderId->toString();
        }

        return $requests;
    }
}
