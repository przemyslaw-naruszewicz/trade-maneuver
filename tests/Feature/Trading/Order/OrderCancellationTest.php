<?php

declare(strict_types=1);

namespace Tests\Feature\Trading\Order;

use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Trading\Operator\Support\OperatorAccounts;
use Tests\Feature\Trading\Order\Support\OrderDecisions;
use Tests\Feature\Trading\Order\Support\OrdersAwaitingApproval;
use Tests\Support\Trading\DeterministicBrokerGateway;
use Tests\Support\Trading\DeterministicTradingSessionCalendar;
use Tests\TestCase;
use TradeManeuver\Trading\Application\Order\Command\CancelOrder\CancelOrderCommand;
use TradeManeuver\Trading\Application\Order\Exception\OrderCancellationRefusedException;
use TradeManeuver\Trading\Application\Order\Exception\UnknownOrderException;
use TradeManeuver\Trading\Application\Port\BrokerGatewayInterface;
use TradeManeuver\Trading\Application\Port\CommandBusInterface;
use TradeManeuver\Trading\Application\Port\TradingSessionCalendarInterface;
use TradeManeuver\Trading\Application\Workflow\OrderSubmission\OrderSubmissionOrchestrator;
use TradeManeuver\Trading\Domain\Order\ValueObject\OrderId;
use TradeManeuver\Trading\Infrastructure\Messaging\Jobs\RecordSignalOutcomeJob;
use TradeManeuver\Trading\Infrastructure\Messaging\Jobs\RequestOrderCancellationJob;

/**
 * The operator's cancellation of an order through the command bus, against PostgreSQL, with the deterministic broker
 * gateway in place of the broker and the deterministic trading session calendar, which has DEMO open. Each order's
 * signal validity ends at 2026-11-10T16:00:00Z. The order of a trade signal for DEMO_A with the reference price 68.00
 * EUR has the limit price 69.36 EUR and the quantity 14 under the settings 1000.00 EUR and 2 %.
 */
final class OrderCancellationTest extends TestCase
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

    public function test_an_order_fully_filled_while_the_operator_cancels_it_ends_with_order_filled(): void
    {
        $this->brokerGateway->fillInParts('DEMO_A', 5, 9);
        $orderId = $this->openOrderOf('DEMO_A');
        $this->brokerGateway->deliverFills($this->commandBus());

        $this->cancel($orderId);
        $this->brokerGateway->deliverFills($this->commandBus());
        $this->runQueuedCancellationRequests();
        $this->brokerGateway->confirmCancellations($this->commandBus());

        $order = DB::table('trading_orders')->where('id', $orderId)->sole();
        $this->assertSame('filled', $order->status);
        $this->assertSame('operator', $order->cancellation_reason);
        $this->assertSame('complete', $order->execution_progress);
        $this->assertSame(14, $order->executed_quantity);
        $this->assertSame(14, $order->quantity);
        $this->assertSame(1, $this->recordingJobs(), 'The fill was expected to queue the recording of the signal outcome once.');
        $this->recordQueuedSignalOutcomes();
        $this->assertSame([['outcome' => 'OrderFilled', 'executedQuantity' => 14]], $this->signalOutcomes());
    }

    public function test_signal_validity_ending_during_an_operator_cancellation_still_ends_with_order_cancelled(): void
    {
        $this->brokerGateway->fillInParts('DEMO_A', 5);
        $orderId = $this->openOrderOf('DEMO_A');
        $this->brokerGateway->deliverFills($this->commandBus());
        $this->brokerGateway->timeOutNextCancellations(1);

        $this->cancel($orderId);
        $this->runQueuedCancellationRequests();
        $this->travelTo(CarbonImmutable::parse(self::VALID_UNTIL));
        $this->signalValidityEnds();

        $order = DB::table('trading_orders')->where('id', $orderId)->sole();
        $this->assertSame('cancelling', $order->status);
        $this->assertSame('operator', $order->cancellation_reason, 'The reason recorded when the cancellation was requested was expected to stay.');
        $this->assertSame(['tm-'.$orderId, 'tm-'.$orderId], $this->cancellationRequests(), 'The end of signal validity was expected to request the cancellation that timed out again.');
        $this->assertSame(0, DB::table('trading_audit_records')->where('entity_id', $orderId)->where('action', 'cancellation_started')->where('actor', 'trade-maneuver')->count(), 'The end of signal validity was expected not to start another cancellation.');

        $this->travelTo(CarbonImmutable::parse('2026-11-10T16:00:05Z'));
        $this->brokerGateway->confirmCancellations($this->commandBus());

        $order = DB::table('trading_orders')->where('id', $orderId)->sole();
        $this->assertSame('cancelled', $order->status);
        $this->assertSame('partial', $order->execution_progress);
        $this->assertSame(5, $order->executed_quantity);
        $this->assertSame('2026-11-10 16:00:05+00', $order->ended_at);
        $this->recordQueuedSignalOutcomes();
        $this->assertSame([['outcome' => 'OrderCancelled', 'executedQuantity' => 5]], $this->signalOutcomes());
    }

    public function test_a_failed_cancellation_request_leaves_the_order_cancelling_and_the_next_run_of_the_time_event_requests_it_again(): void
    {
        $orderId = $this->openOrderOf('DEMO_A');
        $this->brokerGateway->timeOutNextCancellations(1);

        $this->cancel($orderId);
        $this->runQueuedCancellationRequests();
        $this->brokerGateway->confirmCancellations($this->commandBus());

        $this->assertSame('cancelling', $this->statusOf($orderId), 'Trade Maneuver was expected not to assume a cancellation the broker did not confirm.');

        $this->travelTo(CarbonImmutable::parse('2026-11-09T11:01:00Z'));
        $this->signalValidityEnds();
        $this->brokerGateway->confirmCancellations($this->commandBus());

        $this->assertSame(['tm-'.$orderId, 'tm-'.$orderId], $this->cancellationRequests(), 'The next run was expected to request the cancellation again before the signal validity ends.');
        $order = DB::table('trading_orders')->where('id', $orderId)->sole();
        $this->assertSame('cancelled', $order->status);
        $this->assertSame('2026-11-09 11:01:00+00', $order->ended_at);
    }

    public function test_each_run_of_the_time_event_requests_again_the_cancellation_of_every_order_the_operator_cancelled(): void
    {
        $demoA = $this->openOrderOf('DEMO_A');
        $demoB = $this->openOrderOf('DEMO_B');
        $this->cancel($demoA);
        $this->cancel($demoB);
        DB::table('jobs')->delete();

        $this->signalValidityEnds();

        $this->assertEqualsCanonicalizing(['tm-'.$demoA, 'tm-'.$demoB], $this->cancellationRequests());
    }

    public function test_the_cancellation_of_an_approved_order_is_audited_with_the_operator_as_the_reason_and_queues_its_signal_outcome(): void
    {
        $this->addOrder('DEMO_A', self::VALID_UNTIL, '68.00');
        $orderId = $this->orderIdOf('DEMO_A');
        $this->approveOrderOf('DEMO_A');
        DB::table('jobs')->delete();

        $this->cancel($orderId);

        $audit = DB::table('trading_audit_records')->where('entity_id', $orderId)->where('action', 'cancelled')->sole();
        $this->assertSame('operator:'.$this->operatorModel()->id, $audit->actor);
        $this->assertEquals([
            'tradeSignalId' => (string) DB::table('trading_orders')->where('id', $orderId)->value('trade_signal_id'),
            'executedQuantity' => '0',
            'reason' => 'operator',
        ], json_decode((string) $audit->values, true, 512, JSON_THROW_ON_ERROR));
        $this->assertSame(1, $this->recordingJobs());
        $this->assertSame([], $this->cancellationRequests(), 'An approved order was expected never to reach the broker.');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function identitiesOfNoOrder(): iterable
    {
        yield 'an order identity of no order' => ['01a28f4f-0000-7000-8000-000000000099'];
        yield 'not an order identity' => ['not-an-order'];
    }

    #[DataProvider('identitiesOfNoOrder')]
    public function test_the_cancellation_of_an_order_that_does_not_exist_is_refused_as_unknown(string $orderId): void
    {
        $this->expectException(UnknownOrderException::class);

        $this->cancel($orderId);
    }

    public function test_a_cancellation_the_broker_made_on_its_own_queues_the_signal_outcome_once(): void
    {
        $this->brokerGateway->fillPartlyThenCancelOnItsOwn('DEMO_E', 5);
        $orderId = $this->openOrderOf('DEMO_E');
        $this->brokerGateway->deliverFills($this->commandBus());

        $this->brokerGateway->deliverCancellationsOnItsOwn($this->commandBus());
        $this->brokerGateway->deliverCancellationsOnItsOwn($this->commandBus());

        $this->assertSame('cancelled', $this->statusOf($orderId));
        $this->assertSame(1, $this->recordingJobs(), 'The cancellation was expected to queue the recording of the signal outcome once.');
        $this->recordQueuedSignalOutcomes();
        $this->assertSame([['outcome' => 'OrderCancelled', 'executedQuantity' => 5]], $this->signalOutcomes());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function ordersTheOperatorCannotCancel(): iterable
    {
        yield 'awaiting approval' => ['awaiting_approval'];
        yield 'submitting' => ['submitting'];
        yield 'cancelling' => ['cancelling'];
        yield 'filled' => ['filled'];
        yield 'rejected' => ['rejected'];
        yield 'refused by the operator' => ['refused_by_operator'];
        yield 'lapsed' => ['lapsed'];
        yield 'expired' => ['expired'];
        yield 'cancelled' => ['cancelled'];
    }

    #[DataProvider('ordersTheOperatorCannotCancel')]
    public function test_the_cancellation_of_an_order_that_is_neither_approved_nor_open_is_refused_and_changes_nothing(string $status): void
    {
        $orderId = $this->orderThatIs($status);
        $before = DB::table('trading_orders')->where('id', $orderId)->sole();
        $auditRecords = DB::table('trading_audit_records')->count();
        $jobs = DB::table('jobs')->count();

        try {
            $this->cancel($orderId);
            $this->fail(sprintf('The cancellation of an order that is %s was expected to be refused.', $status));
        } catch (OrderCancellationRefusedException $refusal) {
            $this->assertSame(sprintf('The order "%s" cannot be cancelled in its current status, so nothing changed.', $orderId), $refusal->getMessage());
        }

        $this->assertEquals($before, DB::table('trading_orders')->where('id', $orderId)->sole());
        $this->assertSame($auditRecords, DB::table('trading_audit_records')->count(), 'A refused cancellation was expected to leave no audit record.');
        $this->assertSame($jobs, DB::table('jobs')->count(), 'A refused cancellation was expected to queue nothing.');
        $this->assertSame([], $this->cancellationRequestsOf($orderId, $status));
    }

    /**
     * An order of DEMO_A in the status given, reached through the application's use cases.
     */
    private function orderThatIs(string $status): string
    {
        $this->addOrder('DEMO_A', self::VALID_UNTIL, '68.00');
        $orderId = $this->orderIdOf('DEMO_A');
        match ($status) {
            'refused_by_operator' => $this->refuseOrderOf('DEMO_A'),
            'lapsed' => $this->endSignalValidity(),
            'submitting' => $this->submitWith(fn () => $this->brokerGateway->loseNextSubmissionResponses(1), $orderId),
            'rejected' => $this->submitWith(fn () => $this->brokerGateway->rejectOrders('DEMO_A'), $orderId),
            'filled' => $this->submitWith(fn () => $this->brokerGateway->fillCompletely('DEMO_A'), $orderId, fn () => $this->brokerGateway->deliverFills($this->commandBus())),
            'cancelling' => $this->submitWith(fn () => null, $orderId, fn () => $this->endSignalValidity()),
            'expired' => $this->submitWith(fn () => null, $orderId, $this->endSignalValidityAndConfirmTheCancellation(...)),
            'cancelled' => $this->cancelApprovedOrderOf('DEMO_A', $orderId),
            default => null,
        };
        DB::table('jobs')->delete();
        $this->assertSame($status, $this->statusOf($orderId));

        return $orderId;
    }

    /**
     * Scripts the broker, approves the order, submits it, and then lets the broker or the clock act on it.
     */
    private function submitWith(callable $scriptTheBroker, string $orderId, ?callable $afterwards = null): void
    {
        $scriptTheBroker();
        $this->approveOrderOf('DEMO_A');
        $this->app->make(OrderSubmissionOrchestrator::class)->submit(new OrderId($orderId));
        if ($afterwards !== null) {
            $afterwards();
        }
    }

    private function endSignalValidityAndConfirmTheCancellation(): void
    {
        $this->endSignalValidity();
        $this->brokerGateway->confirmCancellations($this->commandBus());
    }

    private function cancelApprovedOrderOf(string $symbol, string $orderId): void
    {
        $this->approveOrderOf($symbol);
        $this->cancel($orderId);
    }

    private function endSignalValidity(): void
    {
        $this->travelTo(CarbonImmutable::parse(self::VALID_UNTIL));
        $this->signalValidityEnds();
    }

    /**
     * @return list<string> the cancellation requests the broker received for the order after the one the end of
     *                      signal validity made a cancelling or an expired order send
     */
    private function cancellationRequestsOf(string $orderId, string $status): array
    {
        $requests = $this->cancellationRequests();

        return in_array($status, ['cancelling', 'expired'], true) ? array_values(array_diff_key($requests, [0 => 'tm-'.$orderId])) : $requests;
    }

    private function commandBus(): CommandBusInterface
    {
        return $this->app->make(CommandBusInterface::class);
    }

    private function cancel(string $orderId): void
    {
        $this->commandBus()->dispatch(new CancelOrderCommand($orderId, $this->operatorModel()->id));
    }

    /**
     * Adds the order of a trade signal for the instrument with the reference price 68.00 EUR, approves it, and submits
     * it to the broker, which accepts it.
     */
    private function openOrderOf(string $symbol): string
    {
        $this->addOrder($symbol, self::VALID_UNTIL, '68.00');
        $orderId = $this->orderIdOf($symbol);
        $this->approveOrderOf($symbol);
        $this->app->make(OrderSubmissionOrchestrator::class)->submit(new OrderId($orderId));
        DB::table('jobs')->delete();
        $this->assertSame('open', $this->statusOf($orderId));

        return $orderId;
    }

    /**
     * Runs the queued cancellation requests as a queue worker does, and leaves the other queued jobs in place.
     */
    private function runQueuedCancellationRequests(): void
    {
        foreach (DB::table('jobs')->orderBy('id')->get(['id', 'payload']) as $queued) {
            $job = unserialize(json_decode((string) $queued->payload, true, 512, JSON_THROW_ON_ERROR)['data']['command']);
            if ($job instanceof RequestOrderCancellationJob) {
                $this->app->call([$job, 'handle']);
                DB::table('jobs')->where('id', $queued->id)->delete();
            }
        }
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
                $job->handle($this->commandBus());
            }
        }
    }

    private function recordingJobs(): int
    {
        return DB::table('jobs')->where('payload', 'like', '%RecordSignalOutcomeJob%')->count();
    }

    /**
     * @return list<array{outcome: string, executedQuantity?: int}> the outcome and executed quantity of each signal outcome in the outbox
     */
    private function signalOutcomes(): array
    {
        $outcomes = [];
        foreach (DB::table('trading_outbox_messages')->orderBy('id')->pluck('payload') as $payload) {
            $message = json_decode((string) $payload, true, 512, JSON_THROW_ON_ERROR);
            $outcome = ['outcome' => $message['outcome']];
            if (array_key_exists('executedQuantity', $message)) {
                $outcome['executedQuantity'] = $message['executedQuantity'];
            }
            $outcomes[] = $outcome;
        }

        return $outcomes;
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

    private function statusOf(string $orderId): string
    {
        return (string) DB::table('trading_orders')->where('id', $orderId)->value('status');
    }
}
