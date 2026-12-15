<?php

declare(strict_types=1);

namespace Tests\Feature\Trading\Order;

use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\Feature\Trading\Operator\Support\OperatorAccounts;
use Tests\Feature\Trading\Order\Support\OrderChangedOnSave;
use Tests\Feature\Trading\Order\Support\OrderDecisions;
use Tests\Feature\Trading\Order\Support\OrdersAwaitingApproval;
use Tests\Support\Trading\DeterministicBrokerGateway;
use Tests\Support\Trading\DeterministicTradingSessionCalendar;
use Tests\TestCase;
use TradeManeuver\Trading\Application\Order\Command\StartOrderSubmission\StartOrderSubmissionCommand;
use TradeManeuver\Trading\Application\Port\BrokerGatewayInterface;
use TradeManeuver\Trading\Application\Port\CommandBusInterface;
use TradeManeuver\Trading\Application\Port\Exception\BrokerUnavailableException;
use TradeManeuver\Trading\Application\Port\TradingSessionCalendarInterface;
use TradeManeuver\Trading\Application\Workflow\OrderSubmission\OrderSubmissionOrchestrator;
use TradeManeuver\Trading\Domain\Order\Exception\InvalidOrderValueException;
use TradeManeuver\Trading\Domain\Order\Repository\OrderRepositoryInterface;
use TradeManeuver\Trading\Domain\Order\ValueObject\OrderId;
use TradeManeuver\Trading\Infrastructure\Messaging\Jobs\RecordSignalOutcomeJob;

/**
 * The scheduled step that resolves uncertain submissions by status queries, against PostgreSQL, with the deterministic
 * broker gateway in place of the broker and the deterministic trading session calendar, which has DEMO open. Orders are
 * submitted at 2026-11-09T11:00:00Z, and the signal validity of each ends at 2026-11-10T16:00:00Z. The step runs every
 * 60 seconds, queries an order submitting for at least 120 seconds, and waits at most 240 seconds between the queries
 * of an order. The order of a trade signal with the reference price 80.00 EUR has the limit price 81.60 EUR and the
 * quantity 12 under the settings 1000.00 EUR and 2 %.
 */
final class SubmissionResolutionTest extends TestCase
{
    use OperatorAccounts;
    use OrderDecisions;
    use OrdersAwaitingApproval;
    use RefreshDatabase;

    private const string SUBMITTED_AT = '2026-11-09T11:00:00Z';

    private const string AFTER_GRACE_PERIOD = '2026-11-09T11:02:00Z';

    private const string VALID_UNTIL = '2026-11-10T16:00:00Z';

    private DeterministicBrokerGateway $brokerGateway;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'trading.submission_resolution.interval_seconds' => 60,
            'trading.submission_resolution.grace_period_seconds' => 120,
            'trading.submission_resolution.max_backoff_seconds' => 240,
        ]);
        $this->travelTo(CarbonImmutable::parse(self::SUBMITTED_AT));
        $this->brokerGateway = new DeterministicBrokerGateway;
        $this->app->instance(BrokerGatewayInterface::class, $this->brokerGateway);
        $this->app->instance(TradingSessionCalendarInterface::class, new DeterministicTradingSessionCalendar);
        $this->createEnrolledOperator();
        $this->addTheInvestmentConfiguration();
    }

    public function test_an_order_found_open_with_part_of_its_quantity_executed_becomes_open_with_partial_execution_progress(): void
    {
        $this->brokerGateway->executeOnAcceptance('DEMO_A', 5);
        $orderId = $this->submittingOrderOf('DEMO_A');
        $this->travelTo(CarbonImmutable::parse(self::AFTER_GRACE_PERIOD));

        $this->uncertainSubmissionsResolve();

        $order = DB::table('trading_orders')->where('id', $orderId)->sole();
        $this->assertSame('open', $order->status);
        $this->assertSame('DEMO-BROKER-ORDER-1', $order->broker_order_id);
        $this->assertSame('partial', $order->execution_progress);
        $this->assertSame(5, $order->executed_quantity);
        $this->assertSame(12, $order->quantity);
        $this->assertNull($order->ended_at);
        $this->assertSame(['tm-'.$orderId], $this->statusQueries());
        $this->assertSame(0, $this->recordingJobs(), 'An open order has no signal outcome yet.');
        $this->assertSubmittedOnce();
    }

    public function test_an_order_found_rejected_ends_as_rejected_with_order_rejected(): void
    {
        $this->brokerGateway->rejectOrders('DEMO_D');
        $orderId = $this->submittingOrderOf('DEMO_D');
        $this->travelTo(CarbonImmutable::parse(self::AFTER_GRACE_PERIOD));

        $this->uncertainSubmissionsResolve();
        $this->recordQueuedSignalOutcomes();

        $order = DB::table('trading_orders')->where('id', $orderId)->sole();
        $this->assertSame('rejected', $order->status);
        $this->assertNull($order->broker_order_id);
        $this->assertSame('2026-11-09 11:02:00+00', $order->ended_at);
        $outcome = $this->onlySignalOutcome();
        $this->assertSame('OrderRejected', $outcome['outcome']);
        $this->assertArrayNotHasKey('executedQuantity', $outcome);
        $this->assertSubmittedOnce();
    }

    public function test_an_order_found_completely_filled_ends_as_filled_with_order_filled(): void
    {
        $this->brokerGateway->executeOnAcceptance('DEMO_A', 12);
        $orderId = $this->submittingOrderOf('DEMO_A');
        $this->travelTo(CarbonImmutable::parse(self::AFTER_GRACE_PERIOD));

        $this->uncertainSubmissionsResolve();
        $this->recordQueuedSignalOutcomes();

        $order = DB::table('trading_orders')->where('id', $orderId)->sole();
        $this->assertSame('filled', $order->status);
        $this->assertSame('DEMO-BROKER-ORDER-1', $order->broker_order_id);
        $this->assertSame('complete', $order->execution_progress);
        $this->assertSame(12, $order->executed_quantity);
        $this->assertSame('2026-11-09 11:02:00+00', $order->ended_at);
        $outcome = $this->onlySignalOutcome();
        $this->assertSame('OrderFilled', $outcome['outcome']);
        $this->assertSame(12, $outcome['executedQuantity']);
        $this->assertSubmittedOnce();
    }

    public function test_an_order_found_cancelled_by_the_broker_ends_as_cancelled_with_order_cancelled_and_the_executed_quantity(): void
    {
        $this->brokerGateway->executeOnAcceptance('DEMO_A', 5);
        $this->brokerGateway->cancelOrdersOnItsOwn('DEMO_A');
        $orderId = $this->submittingOrderOf('DEMO_A');
        $this->travelTo(CarbonImmutable::parse(self::AFTER_GRACE_PERIOD));

        $this->uncertainSubmissionsResolve();
        $this->recordQueuedSignalOutcomes();

        $order = DB::table('trading_orders')->where('id', $orderId)->sole();
        $this->assertSame('cancelled', $order->status);
        $this->assertSame('DEMO-BROKER-ORDER-1', $order->broker_order_id);
        $this->assertSame('partial', $order->execution_progress);
        $this->assertSame(5, $order->executed_quantity);
        $this->assertNull($order->cancellation_reason);
        $this->assertSame('2026-11-09 11:02:00+00', $order->ended_at);
        $outcome = $this->onlySignalOutcome();
        $this->assertSame('OrderCancelled', $outcome['outcome']);
        $this->assertSame(5, $outcome['executedQuantity']);
        $this->assertSame(['OrderCancelled', 5], array_values((array) DB::table('trading_trade_signals')->where('id', $this->tradeSignalIdOf($orderId))->first(['outcome', 'outcome_executed_quantity'])));
        $this->assertSubmittedOnce();
    }

    public function test_an_order_the_broker_does_not_know_stays_submitting_and_its_status_is_queried_again_with_backoff(): void
    {
        $orderId = $this->submittingOrderOf('DEMO_A', brokerReceivesIt: false);
        $signalId = $this->tradeSignalIdOf($orderId);
        $log = Log::spy();

        foreach (['11:02:00', '11:03:00', '11:04:00', '11:05:00'] as $time) {
            $this->travelTo(CarbonImmutable::parse('2026-11-09T'.$time.'Z'));
            $this->uncertainSubmissionsResolve();
        }

        $this->assertSame('submitting', $this->statusOf($orderId));
        $this->assertSame(['tm-'.$orderId, 'tm-'.$orderId, 'tm-'.$orderId], $this->statusQueries(), 'The status was expected to be queried at 11:02, at 11:03, and after a doubled wait at 11:05.');
        $this->assertSame(0, $this->recordingJobs());
        foreach ([[1, '2026-11-09T11:02:30+00:00'], [2, '2026-11-09T11:04:30+00:00'], [3, '2026-11-09T11:08:30+00:00']] as [$failedResolutions, $nextQueryAt]) {
            $log->shouldHaveReceived('error', ['The broker does not know an order whose submission is uncertain. The order stays submitting, and its status is queried again later.', [
                'signalId' => $signalId,
                'orderId' => $orderId,
                'clientOrderId' => 'tm-'.$orderId,
                'failedResolutions' => $failedResolutions,
                'nextQueryAt' => $nextQueryAt,
            ]])->once();
        }
        $this->assertSubmittedOnce();
    }

    public function test_an_order_whose_status_query_fails_stays_submitting_until_a_later_query_finds_it(): void
    {
        $orderId = $this->submittingOrderOf('DEMO_A');
        $signalId = $this->tradeSignalIdOf($orderId);
        $this->brokerGateway->timeOutNextStatusQueries(1);
        $this->travelTo(CarbonImmutable::parse(self::AFTER_GRACE_PERIOD));
        $log = Log::spy();

        $this->uncertainSubmissionsResolve();

        $this->assertSame('submitting', $this->statusOf($orderId));
        $log->shouldHaveReceived('error')->withArgs(fn (string $message, array $context): bool => $message === 'The broker did not answer the status query of an order whose submission is uncertain. The order stays submitting, and its status is queried again later.'
            && $context['signalId'] === $signalId
            && $context['orderId'] === $orderId
            && $context['clientOrderId'] === 'tm-'.$orderId
            && $context['failedResolutions'] === 1
            && $context['nextQueryAt'] === '2026-11-09T11:02:30+00:00'
            && $context['exception'] instanceof BrokerUnavailableException)->once();

        $this->travelTo(CarbonImmutable::parse('2026-11-09T11:03:00Z'));
        $this->uncertainSubmissionsResolve();

        $this->assertSame('open', $this->statusOf($orderId));
        $this->assertSame(['tm-'.$orderId, 'tm-'.$orderId], $this->statusQueries());
        $this->assertSame(0, DB::table('trading_submission_resolutions')->where('order_id', $orderId)->count(), 'The backoff of a resolved order was expected to be removed.');
        $this->assertSubmittedOnce();
    }

    public function test_an_order_the_broker_does_not_know_until_its_signal_validity_ends_lapses_and_its_trade_signal_is_declined_with_signal_expired(): void
    {
        $orderId = $this->submittingOrderOf('DEMO_A', brokerReceivesIt: false);
        $this->travelTo(CarbonImmutable::parse(self::AFTER_GRACE_PERIOD));
        $this->uncertainSubmissionsResolve();
        $this->travelTo(CarbonImmutable::parse('2026-11-10T15:58:00Z'));
        $this->uncertainSubmissionsResolve();
        $this->assertSame('submitting', $this->statusOf($orderId), 'The order was expected to stay submitting while its signal validity lasts.');

        $this->travelTo(CarbonImmutable::parse(self::VALID_UNTIL));
        $this->uncertainSubmissionsResolve();
        $this->recordQueuedSignalOutcomes();

        $order = DB::table('trading_orders')->where('id', $orderId)->sole();
        $this->assertSame('lapsed', $order->status);
        $this->assertNull($order->broker_order_id);
        $this->assertSame('2026-11-10 16:00:00+00', $order->ended_at);
        $this->assertSame('2026-11-09 11:00:00+00', $order->submission_started_at);
        $outcome = $this->onlySignalOutcome();
        $this->assertSame('SignalDeclined', $outcome['outcome']);
        $this->assertSame('SignalExpired', $outcome['reason']);
        $this->assertSame(['tm-'.$orderId, 'tm-'.$orderId, 'tm-'.$orderId], $this->statusQueries());
        $this->assertSubmittedOnce();
    }

    public function test_an_order_whose_broker_cannot_be_reached_across_its_signal_validity_end_never_lapses_and_once_found_open_expires_through_cancelling(): void
    {
        $orderId = $this->submittingOrderOf('DEMO_A');
        $this->brokerGateway->timeOutNextStatusQueries(3);
        foreach (['2026-11-09T11:02:00Z', self::VALID_UNTIL, '2026-11-10T16:05:00Z'] as $time) {
            $this->travelTo(CarbonImmutable::parse($time));
            $this->uncertainSubmissionsResolve();
            $this->signalValidityEnds();
        }
        $this->assertSame(['tm-'.$orderId, 'tm-'.$orderId, 'tm-'.$orderId], $this->statusQueries(), 'The status was expected to be queried past the end of signal validity.');
        $this->assertSame('submitting', $this->statusOf($orderId), 'An order was expected never to lapse while the broker cannot be reached.');
        $this->assertSame(0, $this->recordingJobs());

        $this->travelTo(CarbonImmutable::parse('2026-11-10T16:10:00Z'));
        $this->uncertainSubmissionsResolve();
        $this->assertSame('open', $this->statusOf($orderId), 'The order found open was expected to become open.');
        $this->signalValidityEnds();
        $this->assertSame('cancelling', $this->statusOf($orderId));
        $this->brokerGateway->confirmCancellations($this->app->make(CommandBusInterface::class));
        $this->recordQueuedSignalOutcomes();

        $order = DB::table('trading_orders')->where('id', $orderId)->sole();
        $this->assertSame('expired', $order->status);
        $this->assertSame('end_of_signal_validity', $order->cancellation_reason);
        $this->assertSame(0, $order->executed_quantity);
        $this->assertSame('2026-11-10 16:10:00+00', $order->ended_at);
        $outcome = $this->onlySignalOutcome();
        $this->assertSame('OrderExpired', $outcome['outcome']);
        $this->assertSame(0, $outcome['executedQuantity']);
        $this->assertSame(0, DB::table('trading_audit_records')->where('entity_id', $orderId)->where('action', 'lapsed')->count());
        $this->assertSubmittedOnce();
    }

    public function test_a_crash_after_the_submission_intent_was_committed_is_resolved_by_a_status_query(): void
    {
        $this->addOrder('DEMO_A', self::VALID_UNTIL, '80.00');
        $orderId = $this->orderIdOf('DEMO_A');
        $this->approveOrderOf('DEMO_A');
        DB::table('jobs')->delete();
        $submission = $this->app->make(CommandBusInterface::class)->dispatch(new StartOrderSubmissionCommand(new OrderId($orderId)));
        $this->assertNotNull($submission);
        // The broker receives the submission, and the process crashes before it records the result.
        $this->brokerGateway->submitOrder($submission);
        // The queue runs the submission job again after the crash.
        $this->app->make(OrderSubmissionOrchestrator::class)->submit(new OrderId($orderId));
        $this->assertSame('submitting', $this->statusOf($orderId));
        $this->travelTo(CarbonImmutable::parse(self::AFTER_GRACE_PERIOD));

        $this->uncertainSubmissionsResolve();

        $order = DB::table('trading_orders')->where('id', $orderId)->sole();
        $this->assertSame('open', $order->status);
        $this->assertSame('DEMO-BROKER-ORDER-1', $order->broker_order_id);
        $this->assertSame(['tm-'.$orderId], $this->statusQueries());
        $this->assertSubmittedOnce();
    }

    public function test_the_scheduled_step_queries_only_a_submitting_order_and_only_once_its_grace_period_has_passed(): void
    {
        $orderId = $this->submittingOrderOf('DEMO_A');
        $this->addOrder('DEMO_B', self::VALID_UNTIL, '80.00');
        $this->approveOrderOf('DEMO_B');
        $this->addOrder('DEMO_C', self::VALID_UNTIL, '80.00');
        $this->approveOrderOf('DEMO_C');
        $this->app->make(OrderSubmissionOrchestrator::class)->submit(new OrderId($this->orderIdOf('DEMO_C')));
        $this->assertSame(['approved', 'open'], [$this->statusOf($this->orderIdOf('DEMO_B')), $this->statusOf($this->orderIdOf('DEMO_C'))]);

        $this->travelTo(CarbonImmutable::parse('2026-11-09T11:01:59Z'));
        $this->uncertainSubmissionsResolve();
        $this->assertSame([], $this->statusQueries(), 'No order was expected to be queried within its grace period.');

        $this->travelTo(CarbonImmutable::parse(self::AFTER_GRACE_PERIOD));
        $this->uncertainSubmissionsResolve();

        $this->assertSame(['tm-'.$orderId], $this->statusQueries(), 'Only the submitting order was expected to be queried, once its grace period passed.');
        $this->assertEachOrderSubmittedOnce(2);
    }

    public function test_the_wait_before_the_next_query_of_an_order_doubles_after_each_failed_resolution_up_to_the_maximum(): void
    {
        $this->submittingOrderOf('DEMO_A');
        $this->brokerGateway->timeOutNextStatusQueries(100);

        $queriedAt = [];
        for ($minute = 2; $minute <= 14; $minute++) {
            $time = sprintf('11:%02d', $minute);
            $this->travelTo(CarbonImmutable::parse('2026-11-09T'.$time.':00Z'));
            $queries = count($this->statusQueries());
            $this->uncertainSubmissionsResolve();
            if (count($this->statusQueries()) > $queries) {
                $queriedAt[] = $time;
            }
        }

        // The waits after the failed resolutions are 60, 120, 240, and 240 seconds, the maximum.
        $this->assertSame(['11:02', '11:03', '11:05', '11:09', '11:13'], $queriedAt);
        $this->assertSubmittedOnce();
    }

    public function test_the_logs_and_audit_records_of_an_order_the_broker_cancelled_and_of_one_lapsed_while_submitting_carry_their_identifiers(): void
    {
        $this->brokerGateway->executeOnAcceptance('DEMO_A', 5);
        $this->brokerGateway->cancelOrdersOnItsOwn('DEMO_A');
        $cancelledOrderId = $this->submittingOrderOf('DEMO_A');
        $cancelledSignalId = $this->tradeSignalIdOf($cancelledOrderId);
        $lapsingOrderId = $this->submittingOrderOf('DEMO_B', brokerReceivesIt: false);
        $lapsingSignalId = $this->tradeSignalIdOf($lapsingOrderId);
        $this->travelTo(CarbonImmutable::parse(self::VALID_UNTIL));
        $log = Log::spy();

        $this->uncertainSubmissionsResolve();

        $this->assertSame([
            ['accepted', 'trade-maneuver', '2026-11-10 16:00:00+00', self::sortedByKey(['tradeSignalId' => $cancelledSignalId, 'clientOrderId' => 'tm-'.$cancelledOrderId, 'brokerOrderId' => 'DEMO-BROKER-ORDER-1'])],
            ['cancelled', 'trade-maneuver', '2026-11-10 16:00:00+00', self::sortedByKey(['tradeSignalId' => $cancelledSignalId, 'clientOrderId' => 'tm-'.$cancelledOrderId, 'brokerOrderId' => 'DEMO-BROKER-ORDER-1', 'executedQuantity' => '5'])],
        ], $this->auditRecordsOf($cancelledOrderId, ['accepted', 'cancelled']));
        $this->assertSame([
            ['lapsed', 'trade-maneuver', '2026-11-10 16:00:00+00', self::sortedByKey(['tradeSignalId' => $lapsingSignalId, 'previousStatus' => 'submitting', 'clientOrderId' => 'tm-'.$lapsingOrderId])],
        ], $this->auditRecordsOf($lapsingOrderId, ['lapsed']));
        $log->shouldHaveReceived('info', ['The broker cancelled an order on its own.', [
            'signalId' => $cancelledSignalId,
            'orderId' => $cancelledOrderId,
            'clientOrderId' => 'tm-'.$cancelledOrderId,
            'brokerOrderId' => 'DEMO-BROKER-ORDER-1',
            'executedQuantity' => 5,
        ]])->once();
        $log->shouldHaveReceived('info', ['The broker does not know an order whose signal validity ended while it was submitting, so the order lapsed.', [
            'signalId' => $lapsingSignalId,
            'orderId' => $lapsingOrderId,
            'clientOrderId' => 'tm-'.$lapsingOrderId,
            'previousStatus' => 'submitting',
        ]])->once();
        $this->assertEachOrderSubmittedOnce(2);
    }

    public function test_an_answer_that_contradicts_the_order_keeps_it_submitting_with_backoff_and_does_not_stop_the_step_from_resolving_later_orders(): void
    {
        $this->brokerGateway->executeOnAcceptance('DEMO_A', 12);
        $this->brokerGateway->cancelOrdersOnItsOwn('DEMO_A');
        $contradictedOrderId = $this->submittingOrderOf('DEMO_A');
        $contradictedSignalId = $this->tradeSignalIdOf($contradictedOrderId);
        $this->travelTo(CarbonImmutable::parse('2026-11-09T11:00:01Z'));
        $laterOrderId = $this->submittingOrderOf('DEMO_B');
        $this->travelTo(CarbonImmutable::parse('2026-11-09T11:02:01Z'));
        $log = Log::spy();

        $this->uncertainSubmissionsResolve();

        $this->assertSame(['submitting', 'open'], [$this->statusOf($contradictedOrderId), $this->statusOf($laterOrderId)]);
        $log->shouldHaveReceived('error')->withArgs(fn (string $message, array $context): bool => $message === 'The broker\'s answer to the status query contradicts an order whose submission is uncertain. The order stays submitting, and its status is queried again later.'
            && $context['signalId'] === $contradictedSignalId
            && $context['orderId'] === $contradictedOrderId
            && $context['clientOrderId'] === 'tm-'.$contradictedOrderId
            && $context['failedResolutions'] === 1
            && $context['nextQueryAt'] === '2026-11-09T11:02:31+00:00'
            && $context['exception'] instanceof InvalidOrderValueException)->once();
        $this->assertSame(1, DB::table('trading_submission_resolutions')->where('order_id', $contradictedOrderId)->value('failed_resolutions'));
        $this->assertEachOrderSubmittedOnce(2);
    }

    public function test_an_order_another_operation_changed_while_its_answer_was_recorded_is_left_to_the_next_run_without_backoff(): void
    {
        $orderId = $this->submittingOrderOf('DEMO_A');
        $signalId = $this->tradeSignalIdOf($orderId);
        $this->travelTo(CarbonImmutable::parse(self::AFTER_GRACE_PERIOD));
        $this->app->extend(OrderRepositoryInterface::class, fn (OrderRepositoryInterface $orders): OrderRepositoryInterface => new OrderChangedOnSave($orders));
        $log = Log::spy();

        $this->uncertainSubmissionsResolve();

        $this->assertSame('submitting', $this->statusOf($orderId));
        $log->shouldHaveReceived('info', ['Another operation changed the order at the same time, so the next run of the submission resolution handles it.', [
            'signalId' => $signalId,
            'orderId' => $orderId,
            'clientOrderId' => 'tm-'.$orderId,
        ]])->once();
        $log->shouldNotHaveReceived('error');
        $this->assertSame(0, DB::table('trading_submission_resolutions')->count(), 'A concurrent change was expected not to count as a failed resolution.');
    }

    /**
     * Adds the order of a trade signal for the instrument with the reference price, approves it, and submits it to the
     * broker, which handles the submission, but whose response is lost, or which never receives the submission, so the
     * order stays submitting.
     */
    private function submittingOrderOf(string $symbol, string $referencePrice = '80.00', bool $brokerReceivesIt = true): string
    {
        $this->addOrder($symbol, self::VALID_UNTIL, $referencePrice);
        $orderId = $this->orderIdOf($symbol);
        $this->approveOrderOf($symbol);
        if ($brokerReceivesIt) {
            $this->brokerGateway->loseNextSubmissionResponses(1);
        } else {
            $this->brokerGateway->timeOutNextSubmissions(1);
        }
        $this->app->make(OrderSubmissionOrchestrator::class)->submit(new OrderId($orderId));
        DB::table('jobs')->delete();
        $this->assertSame('submitting', $this->statusOf($orderId));

        return $orderId;
    }

    /**
     * Runs the scheduled step that resolves uncertain submissions, as the scheduler does.
     */
    private function uncertainSubmissionsResolve(): void
    {
        foreach ($this->app->make(Schedule::class)->events() as $event) {
            if ($event->description === 'trading:uncertain-submission-resolution') {
                $event->run($this->app);

                return;
            }
        }
        $this->fail('The scheduled step that resolves uncertain submissions was expected in the schedule.');
    }

    /**
     * Runs the scheduled time event "signal validity ends", as the scheduler does.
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

    private function assertSubmittedOnce(): void
    {
        $this->assertCount(1, $this->brokerGateway->submissions(), 'The order was expected to be submitted once and never again.');
    }

    /**
     * Every order of the scenario reached the broker in one submission at most.
     */
    private function assertEachOrderSubmittedOnce(int $orders): void
    {
        $submissionsPerOrder = [];
        foreach ($this->brokerGateway->submissions() as $submission) {
            $clientOrderId = $submission->clientOrderId->toString();
            $submissionsPerOrder[$clientOrderId] = ($submissionsPerOrder[$clientOrderId] ?? 0) + 1;
        }
        $this->assertSame(array_fill(0, $orders, 1), array_values($submissionsPerOrder), 'Each order was expected to be submitted once and never again.');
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

    /**
     * @return array<string, mixed> the payload of the only signal outcome message
     */
    private function onlySignalOutcome(): array
    {
        $payloads = DB::table('trading_outbox_messages')->pluck('payload');
        $this->assertCount(1, $payloads, 'One signal outcome was expected.');

        return json_decode((string) $payloads->first(), true, 512, JSON_THROW_ON_ERROR);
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

    private function recordingJobs(): int
    {
        return DB::table('jobs')->where('payload', 'like', '%RecordSignalOutcomeJob%')->count();
    }

    private function statusOf(string $orderId): string
    {
        return (string) DB::table('trading_orders')->where('id', $orderId)->value('status');
    }

    /**
     * @return list<string> the client order identities of the status queries the broker received, in order
     */
    private function statusQueries(): array
    {
        $queries = [];
        foreach ($this->brokerGateway->statusQueries() as $clientOrderId) {
            $queries[] = $clientOrderId->toString();
        }

        return $queries;
    }
}
