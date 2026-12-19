<?php

declare(strict_types=1);

namespace Tests\Feature\Trading\Order;

use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Tests\Feature\Trading\Operator\Support\OperatorAccounts;
use Tests\Feature\Trading\Order\Support\ConcurrentSubmissionStartHandler;
use Tests\Feature\Trading\Order\Support\FailingOrderAcceptedHandler;
use Tests\Feature\Trading\Order\Support\OrderDecisions;
use Tests\Feature\Trading\Order\Support\OrdersAwaitingApproval;
use Tests\Support\Trading\DeterministicBrokerGateway;
use Tests\Support\Trading\DeterministicTradingSessionCalendar;
use Tests\TestCase;
use Throwable;
use TradeManeuver\Trading\Application\Order\Command\RecordOrderFill\RecordOrderFillCommand;
use TradeManeuver\Trading\Application\Port\BrokerGatewayInterface;
use TradeManeuver\Trading\Application\Port\CommandBusInterface;
use TradeManeuver\Trading\Application\Port\Exception\BrokerUnavailableException;
use TradeManeuver\Trading\Application\Port\TradingSessionCalendarInterface;
use TradeManeuver\Trading\Application\Workflow\OrderSubmission\OrderSubmissionOrchestrator;
use TradeManeuver\Trading\Domain\Order\Event\OrderAccepted;
use TradeManeuver\Trading\Domain\Order\Event\OrderSubmissionStarted;
use TradeManeuver\Trading\Domain\Order\Repository\Exception\OrderDoesNotExistException;
use TradeManeuver\Trading\Domain\Order\ValueObject\ClientOrderId;
use TradeManeuver\Trading\Domain\Order\ValueObject\ExecutedQuantity;
use TradeManeuver\Trading\Domain\Order\ValueObject\OrderId;
use TradeManeuver\Trading\Infrastructure\Messaging\Jobs\RecordSignalOutcomeJob;
use TradeManeuver\Trading\Infrastructure\Messaging\Jobs\SubmitOrderJob;
use TradeManeuver\Trading\Infrastructure\Messaging\LaravelDomainEventBus;

/**
 * The submission of an approved order and the fills the broker reports, against PostgreSQL, with the deterministic
 * broker gateway in place of the broker and the deterministic trading session calendar, which has no session listed
 * unless a test lists one, so DEMO is open. The order of the trade signal with the reference price 51.00 EUR has the
 * limit price 52.02 EUR and the quantity 19 under the settings 1000.00 EUR and 2 %.
 */
final class OrderSubmissionTest extends TestCase
{
    use OperatorAccounts;
    use OrderDecisions;
    use OrdersAwaitingApproval;
    use RefreshDatabase;

    private DeterministicBrokerGateway $brokerGateway;

    private DeterministicTradingSessionCalendar $tradingSessionCalendar;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-11-09T11:00:00Z'));
        $this->brokerGateway = new DeterministicBrokerGateway;
        $this->brokerGateway->fillCompletely('DEMO_A');
        $this->app->instance(BrokerGatewayInterface::class, $this->brokerGateway);
        $this->tradingSessionCalendar = new DeterministicTradingSessionCalendar;
        $this->app->instance(TradingSessionCalendarInterface::class, $this->tradingSessionCalendar);
        $this->createEnrolledOperator();
        $this->addTheInvestmentConfiguration();
        $this->addOrder('DEMO_A', '2026-11-10T16:00:00Z', '51.00');
    }

    public function test_approving_an_order_queues_its_submission(): void
    {
        $orderId = $this->orderIdOf('DEMO_A');

        $this->approveOrderOf('DEMO_A');

        $jobs = DB::table('jobs')->pluck('payload');
        $this->assertCount(1, $jobs, 'The approval was expected to queue one job.');
        $job = json_decode((string) $jobs[0], true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(SubmitOrderJob::class, $job['displayName']);
        $this->assertStringContainsString($orderId, $job['data']['command']);
        $this->assertSame('approved', DB::table('trading_orders')->value('status'));
        $this->assertSame([], $this->brokerGateway->submissions());
    }

    public function test_outside_a_trading_session_the_submission_sends_no_command_and_logs_the_next_opening(): void
    {
        $orderId = $this->orderIdOf('DEMO_A');
        $this->listTheSessionOfDemoFromNoonUntil1630();
        $this->approveOrderOf('DEMO_A');
        $log = Log::spy();

        $this->submitOrder($orderId);

        $this->assertSame('approved', DB::table('trading_orders')->value('status'));
        $this->assertSame([], $this->brokerGateway->submissions());
        $this->assertSame(0, DB::table('trading_audit_records')->where('entity_id', $orderId)->where('action', 'submission_started')->count());
        $log->shouldHaveReceived('info')->withArgs(fn (string $message, array $context): bool => $message === 'No trading session of the exchange is open, so the order is not submitted until the next one opens.'
            && $context === ['orderId' => $orderId, 'exchange' => 'DEMO', 'nextOpening' => '2026-11-09T12:00:00+00:00'])->once();
    }

    public function test_after_the_last_listed_session_the_log_names_no_next_opening(): void
    {
        $orderId = $this->orderIdOf('DEMO_A');
        $this->tradingSessionCalendar->listSession('DEMO', CarbonImmutable::parse('2026-11-09T09:00:00Z'), CarbonImmutable::parse('2026-11-09T10:00:00Z'));
        $this->approveOrderOf('DEMO_A');
        $log = Log::spy();

        $this->submitOrder($orderId);

        $this->assertSame('approved', DB::table('trading_orders')->value('status'));
        $log->shouldHaveReceived('info')->withArgs(fn (string $message, array $context): bool => $message === 'No trading session of the exchange is open, so the order is not submitted until the next one opens.'
            && $context === ['orderId' => $orderId, 'exchange' => 'DEMO', 'nextOpening' => null])->once();
    }

    public function test_the_time_event_a_trading_session_opens_submits_each_approved_order_once_its_session_is_open(): void
    {
        $this->addOrder('DEMO_B', '2026-11-10T15:00:00Z', '7.00');
        $this->addOrder('DEMO_C', '2026-11-10T14:00:00Z', '24.00');
        $this->listTheSessionOfDemoFromNoonUntil1630();
        $this->approveOrderOf('DEMO_A');
        $this->approveOrderOf('DEMO_B');

        $this->travelTo(CarbonImmutable::parse('2026-11-09T11:59:59Z'));
        $this->submitWaitingOrders();
        $submittedBeforeTheOpening = $this->brokerGateway->submissions();
        $this->travelTo(CarbonImmutable::parse('2026-11-09T12:00:00Z'));
        $this->submitWaitingOrders();
        $submittedAtTheOpening = $this->submittedSymbols();
        $this->submitWaitingOrders();

        $this->assertSame([], $submittedBeforeTheOpening);
        $this->assertSame(['DEMO_B', 'DEMO_A'], $submittedAtTheOpening, 'Each approved order was expected to be submitted, the one with the soonest end of signal validity first.');
        $this->assertSame(['DEMO_B', 'DEMO_A'], $this->submittedSymbols(), 'No order was expected to be submitted again.');
        $this->assertSame(['DEMO_A' => 'open', 'DEMO_B' => 'open', 'DEMO_C' => 'awaiting_approval'], DB::table('trading_orders')->orderBy('instrument_symbol')->pluck('status', 'instrument_symbol')->all());
    }

    public function test_when_another_run_starts_a_submission_at_the_same_time_the_time_event_still_submits_the_other_waiting_orders(): void
    {
        $this->addOrder('DEMO_B', '2026-11-10T15:00:00Z', '7.00');
        $this->approveOrderOf('DEMO_A');
        $this->approveOrderOf('DEMO_B');
        ConcurrentSubmissionStartHandler::$orderId = $this->orderIdOf('DEMO_B');
        $this->app->make(LaravelDomainEventBus::class)->listen(OrderSubmissionStarted::class, ConcurrentSubmissionStartHandler::class);
        $log = Log::spy();

        $failure = null;
        try {
            $this->submitWaitingOrders();
        } catch (Throwable $thrown) {
            $failure = $thrown;
        } finally {
            ConcurrentSubmissionStartHandler::$orderId = null;
        }

        $this->assertNull($failure, 'The time event was expected to leave the order to the other run and go on.');
        $this->assertSame(['DEMO_A'], $this->submittedSymbols());
        $this->assertSame(['DEMO_A' => 'open', 'DEMO_B' => 'approved'], DB::table('trading_orders')->orderBy('instrument_symbol')->pluck('status', 'instrument_symbol')->all());
        $log->shouldHaveReceived('info')->withArgs(fn (string $message, array $context): bool => $message === 'The order changed at the same time, through another run starting its submission or the operator cancelling it, so this run leaves it.'
            && $context === ['orderId' => $this->orderIdOf('DEMO_B')])->once();
    }

    public function test_an_order_that_does_not_exist_is_not_submitted(): void
    {
        $this->expectException(OrderDoesNotExistException::class);

        $this->submitOrder('019a6d6e-0000-7000-8000-000000000000');
    }

    public function test_an_uncertain_submission_result_leaves_the_order_submitting_and_it_is_never_submitted_again(): void
    {
        $orderId = $this->orderIdOf('DEMO_A');
        $this->approveOrderOf('DEMO_A');
        $this->brokerGateway->timeOutNextSubmissions(1);
        $log = Log::spy();

        $this->submitOrder($orderId);
        $this->submitOrder($orderId);

        $this->assertSame('submitting', DB::table('trading_orders')->value('status'));
        $this->assertNull(DB::table('trading_orders')->value('broker_order_id'));
        $this->assertCount(1, $this->brokerGateway->submissions(), 'The fake was expected to record one submit call.');
        $log->shouldHaveReceived('error')->withArgs(fn (string $message, array $context): bool => $message === 'The broker did not confirm the submission of an order, so its outcome is uncertain. The order stays submitting and is not submitted again.'
            && $context['orderId'] === $orderId
            && $context['clientOrderId'] === 'tm-'.$orderId
            && $context['exception'] instanceof BrokerUnavailableException)->once();
        $log->shouldHaveReceived('info')->withArgs(fn (string $message, array $context): bool => $message === 'The order is no longer approved, so it is not submitted again.'
            && $context === ['orderId' => $orderId])->once();
    }

    public function test_when_the_command_that_records_the_acceptance_fails_the_order_stays_submitting_and_the_broker_is_not_called_again(): void
    {
        $orderId = $this->orderIdOf('DEMO_A');
        $this->approveOrderOf('DEMO_A');
        $this->app->make(LaravelDomainEventBus::class)->listen(OrderAccepted::class, FailingOrderAcceptedHandler::class);

        $failure = null;
        try {
            $this->submitOrder($orderId);
        } catch (RuntimeException $exception) {
            $failure = $exception;
        }
        $this->submitOrder($orderId);

        $this->assertSame(FailingOrderAcceptedHandler::MESSAGE, $failure?->getMessage());
        $this->assertSame('submitting', DB::table('trading_orders')->value('status'));
        $this->assertNull(DB::table('trading_orders')->value('broker_order_id'));
        $this->assertCount(1, $this->brokerGateway->submissions(), 'The broker was expected to be called once.');
        $this->assertSame(0, DB::table('trading_audit_records')->where('entity_id', $orderId)->where('action', 'accepted')->count());
    }

    public function test_a_fill_reported_twice_changes_the_executed_quantity_once(): void
    {
        $orderId = $this->orderIdOf('DEMO_A');
        $this->approveOrderOf('DEMO_A');
        $this->submitOrder($orderId);
        $this->travelTo(CarbonImmutable::parse('2026-11-09T11:05:00Z'));

        $this->brokerGateway->deliverFills($this->app->make(CommandBusInterface::class));
        $this->brokerGateway->deliverFills($this->app->make(CommandBusInterface::class));

        $order = DB::table('trading_orders')->sole();
        $this->assertSame('filled', $order->status);
        $this->assertSame(19, $order->quantity);
        $this->assertSame(19, $order->executed_quantity);
        $this->assertSame('complete', $order->execution_progress);
        $this->assertSame('2026-11-09 11:05:00+00', $order->ended_at);
        $this->assertSame(1, DB::table('jobs')->where('payload', 'like', '%RecordSignalOutcomeJob%')->count(), 'The fill was expected to queue the recording of the signal outcome once.');
    }

    public function test_a_partial_fill_reported_twice_changes_the_executed_quantity_once(): void
    {
        $orderId = $this->openOrderOf28Units();

        $this->reportExecutedQuantity($orderId, 12);
        $this->reportExecutedQuantity($orderId, 12);

        $order = DB::table('trading_orders')->where('id', $orderId)->sole();
        $this->assertSame('open', $order->status);
        $this->assertSame(28, $order->quantity);
        $this->assertSame(12, $order->executed_quantity);
        $this->assertSame('partial', $order->execution_progress);
        $this->assertNull($order->ended_at, 'A partly filled order stays open.');
        $this->assertSame(0, DB::table('jobs')->where('payload', 'like', '%RecordSignalOutcomeJob%')->count(), 'A partly filled order has no signal outcome to record.');
    }

    public function test_partial_fills_reported_in_reverse_order_end_with_the_entire_quantity_executed(): void
    {
        $orderId = $this->openOrderOf28Units();

        // The broker reports the executed quantity after each fill: 12 after the fill of 12, and 28 after the fill of 16.
        $this->reportExecutedQuantity($orderId, 28);
        $this->reportExecutedQuantity($orderId, 12);

        $order = DB::table('trading_orders')->where('id', $orderId)->sole();
        $this->assertSame('filled', $order->status);
        $this->assertSame(28, $order->executed_quantity);
        $this->assertSame('complete', $order->execution_progress);
        $this->assertSame(1, DB::table('jobs')->where('payload', 'like', '%RecordSignalOutcomeJob%')->count(), 'The fill was expected to queue the recording of the signal outcome once.');
    }

    public function test_the_logs_and_audit_records_of_a_filled_order_carry_the_full_identifier_chain(): void
    {
        $orderId = $this->orderIdOf('DEMO_A');
        $tradeSignalId = $this->tradeSignalIdOf($orderId);
        $chain = ['tradeSignalId' => $tradeSignalId, 'clientOrderId' => 'tm-'.$orderId, 'brokerOrderId' => 'DEMO-BROKER-ORDER-1'];
        $this->approveOrderOf('DEMO_A');
        $log = Log::spy();

        $this->submitOrder($orderId);
        $this->brokerGateway->deliverFills($this->app->make(CommandBusInterface::class));

        $audits = DB::table('trading_audit_records')->where('entity_type', 'order')->where('entity_id', $orderId)->whereIn('action', ['submission_started', 'accepted', 'filled'])->orderBy('id')->get();
        $this->assertSame(['submission_started', 'accepted', 'filled'], $audits->pluck('action')->all());
        $this->assertSame(['trade-maneuver', 'trade-maneuver', 'trade-maneuver'], $audits->pluck('actor')->all());
        $values = $audits->map(fn (object $audit): array => self::sortedByKey(json_decode((string) $audit->values, true, 512, JSON_THROW_ON_ERROR)))->all();
        $this->assertSame(self::sortedByKey(['tradeSignalId' => $tradeSignalId, 'clientOrderId' => 'tm-'.$orderId]), $values[0]);
        $this->assertSame(self::sortedByKey($chain), $values[1]);
        $this->assertSame(self::sortedByKey([...$chain, 'executedQuantity' => '19']), $values[2]);
        $logChain = ['signalId' => $tradeSignalId, 'orderId' => $orderId, 'clientOrderId' => 'tm-'.$orderId];
        $log->shouldHaveReceived('info', ['The submission of an order to the broker started.', $logChain])->once();
        $log->shouldHaveReceived('info', ['The broker accepted an order.', [...$logChain, 'brokerOrderId' => 'DEMO-BROKER-ORDER-1']])->once();
        $log->shouldHaveReceived('info', ['An order is filled.', [...$logChain, 'brokerOrderId' => 'DEMO-BROKER-ORDER-1', 'executedQuantity' => 19]])->once();
    }

    public function test_a_broker_rejection_ends_the_order_as_rejected_with_its_audit_record_and_queues_the_recording_of_its_signal_outcome(): void
    {
        $orderId = $this->orderIdOf('DEMO_A');
        $tradeSignalId = $this->tradeSignalIdOf($orderId);
        $this->approveOrderOf('DEMO_A');
        DB::table('jobs')->delete();
        $this->brokerGateway->rejectOrders('DEMO_A', 'The limit price does not match the tick size of the instrument.');
        $log = Log::spy();

        $this->submitOrder($orderId);

        $order = DB::table('trading_orders')->where('id', $orderId)->sole();
        $this->assertSame('rejected', $order->status);
        $this->assertNull($order->broker_order_id);
        $this->assertSame('2026-11-09 11:00:00+00', $order->ended_at);
        $this->assertCount(1, $this->brokerGateway->submissions());
        $this->assertSame(1, DB::table('jobs')->where('payload', 'like', '%RecordSignalOutcomeJob%')->count(), 'The rejection was expected to queue the recording of the signal outcome once.');
        $audit = DB::table('trading_audit_records')->where('entity_type', 'order')->where('entity_id', $orderId)->where('action', 'rejected')->sole();
        $this->assertSame('trade-maneuver', $audit->actor);
        $values = ['tradeSignalId' => $tradeSignalId, 'clientOrderId' => 'tm-'.$orderId, 'reason' => 'The limit price does not match the tick size of the instrument.'];
        $this->assertSame(self::sortedByKey($values), self::sortedByKey(json_decode((string) $audit->values, true, 512, JSON_THROW_ON_ERROR)));
        $log->shouldHaveReceived('info', ['The broker rejected an order.', ['signalId' => $tradeSignalId, 'orderId' => $orderId, 'clientOrderId' => 'tm-'.$orderId, 'reason' => $values['reason']]])->once();
    }

    public function test_the_recording_step_ends_the_trade_signal_of_a_rejected_order_with_the_order_rejection(): void
    {
        $orderId = $this->orderIdOf('DEMO_A');
        $tradeSignalId = $this->tradeSignalIdOf($orderId);
        $this->approveOrderOf('DEMO_A');
        $this->brokerGateway->rejectOrders('DEMO_A');
        $this->submitOrder($orderId);
        $this->travelTo(CarbonImmutable::parse('2026-11-09T11:00:05Z'));

        $this->recordSignalOutcomeOf($orderId);

        $tradeSignal = DB::table('trading_trade_signals')->where('id', $tradeSignalId)->sole();
        $this->assertSame('OrderRejected', $tradeSignal->outcome);
        $this->assertNull($tradeSignal->outcome_executed_quantity);
        $message = DB::table('trading_outbox_messages')->sole();
        $this->assertSame('demo-analytics', $message->recipient);
        $this->assertEquals([
            'id' => $tradeSignal->outcome_id,
            'source' => 'trade-maneuver',
            'type' => 'tm.signal-outcome.v1',
            'time' => '2026-11-09T11:00:05.000000Z',
            'signalId' => $tradeSignalId,
            'outcome' => 'OrderRejected',
        ], json_decode((string) $message->payload, true, 512, JSON_THROW_ON_ERROR));
    }

    public function test_the_logs_and_audit_records_of_a_partly_filled_order_carry_the_full_identifier_chain(): void
    {
        $orderId = $this->openOrderOf28Units();
        $tradeSignalId = $this->tradeSignalIdOf($orderId);
        $log = Log::spy();

        $this->reportExecutedQuantity($orderId, 12);

        $audit = DB::table('trading_audit_records')->where('entity_type', 'order')->where('entity_id', $orderId)->where('action', 'partly_filled')->sole();
        $this->assertSame('trade-maneuver', $audit->actor);
        $chain = ['tradeSignalId' => $tradeSignalId, 'clientOrderId' => 'tm-'.$orderId, 'brokerOrderId' => 'DEMO-BROKER-ORDER-1'];
        $this->assertSame(self::sortedByKey([...$chain, 'executedQuantity' => '12']), self::sortedByKey(json_decode((string) $audit->values, true, 512, JSON_THROW_ON_ERROR)));
        $log->shouldHaveReceived('info', ['An order is partly filled.', ['signalId' => $tradeSignalId, 'orderId' => $orderId, 'clientOrderId' => 'tm-'.$orderId, 'brokerOrderId' => 'DEMO-BROKER-ORDER-1', 'executedQuantity' => 12]])->once();
    }

    public function test_the_recording_step_ends_the_trade_signal_of_a_filled_order_with_the_order_fill_once(): void
    {
        $orderId = $this->orderIdOf('DEMO_A');
        $tradeSignalId = $this->tradeSignalIdOf($orderId);
        $this->approveOrderOf('DEMO_A');
        $this->submitOrder($orderId);
        $this->brokerGateway->deliverFills($this->app->make(CommandBusInterface::class));
        $this->travelTo(CarbonImmutable::parse('2026-11-09T11:00:05Z'));
        $log = Log::spy();

        $this->recordSignalOutcomeOf($orderId);
        $this->recordSignalOutcomeOf($orderId);

        $tradeSignal = DB::table('trading_trade_signals')->where('id', $tradeSignalId)->sole();
        $this->assertSame('OrderFilled', $tradeSignal->outcome);
        $this->assertSame(19, $tradeSignal->outcome_executed_quantity);
        $this->assertSame('2026-11-09 11:00:05+00', $tradeSignal->outcome_occurred_at);
        $this->assertSame(1, DB::table('trading_outbox_messages')->count(), 'The signal outcome was expected in the outbox once.');
        $message = DB::table('trading_outbox_messages')->sole();
        $this->assertSame('demo-analytics', $message->recipient);
        $this->assertEquals([
            'id' => $tradeSignal->outcome_id,
            'source' => 'trade-maneuver',
            'type' => 'tm.signal-outcome.v1',
            'time' => '2026-11-09T11:00:05.000000Z',
            'signalId' => $tradeSignalId,
            'outcome' => 'OrderFilled',
            'executedQuantity' => 19,
        ], json_decode((string) $message->payload, true, 512, JSON_THROW_ON_ERROR));
        $audit = DB::table('trading_audit_records')->where('entity_type', 'trade_signal')->where('entity_id', $tradeSignalId)->where('action', 'order_ended')->sole();
        $this->assertSame(
            self::sortedByKey(['outcomeId' => $tradeSignal->outcome_id, 'outcome' => 'OrderFilled', 'executedQuantity' => '19']),
            self::sortedByKey(json_decode((string) $audit->values, true, 512, JSON_THROW_ON_ERROR)),
        );
        $log->shouldHaveReceived('info')->withArgs(fn (string $message, array $context): bool => $message === 'The order of a trade signal ended, so the trade signal ended with its signal outcome.'
            && $context === ['signalId' => $tradeSignalId, 'outcomeId' => $tradeSignal->outcome_id, 'outcome' => 'OrderFilled', 'executedQuantity' => 19])->once();
    }

    /**
     * The order of a trade signal for DEMO_B with the reference price 35.00 EUR: the limit price 35.70 EUR and the
     * quantity 28 under the settings 1000.00 EUR and 2 %, approved, submitted, and accepted by the broker.
     */
    private function openOrderOf28Units(): string
    {
        $this->addOrder('DEMO_B', '2026-11-10T16:00:00Z', '35.00');
        $orderId = $this->orderIdOf('DEMO_B');
        $this->approveOrderOf('DEMO_B');
        $this->submitOrder($orderId);
        DB::table('jobs')->delete();

        return $orderId;
    }

    /**
     * Reports the order's executed quantity as the broker does after a fill, through the command bus.
     */
    private function reportExecutedQuantity(string $orderId, int $executedQuantity): void
    {
        $this->app->make(CommandBusInterface::class)->dispatch(new RecordOrderFillCommand(ClientOrderId::of(new OrderId($orderId)), ExecutedQuantity::of($executedQuantity)));
    }

    private function submitOrder(string $orderId): void
    {
        $this->app->make(OrderSubmissionOrchestrator::class)->submit(new OrderId($orderId));
    }

    /**
     * Runs the scheduled time event "a trading session opens" as the scheduler does.
     */
    private function submitWaitingOrders(): void
    {
        foreach ($this->app->make(Schedule::class)->events() as $event) {
            if ($event->description === 'trading:trading-session-opens') {
                $event->run($this->app);

                return;
            }
        }
        $this->fail('The time event "a trading session opens" was expected in the schedule.');
    }

    /**
     * @return list<string> the symbols of the orders submitted to the broker, in the order of their submission
     */
    private function submittedSymbols(): array
    {
        $symbols = [];
        foreach ($this->brokerGateway->submissions() as $submission) {
            $symbols[] = $submission->instrument->symbol();
        }

        return $symbols;
    }

    private function listTheSessionOfDemoFromNoonUntil1630(): void
    {
        $this->tradingSessionCalendar->listSession('DEMO', CarbonImmutable::parse('2026-11-09T12:00:00Z'), CarbonImmutable::parse('2026-11-09T16:30:00Z'));
    }

    private function recordSignalOutcomeOf(string $orderId): void
    {
        (new RecordSignalOutcomeJob($orderId))->handle($this->app->make(CommandBusInterface::class));
    }

    /**
     * PostgreSQL stores JSONB keys in an order of its own.
     *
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
}
