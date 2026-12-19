<?php

declare(strict_types=1);

namespace Tests\Feature\Trading\Order;

use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Trading\Operator\Support\OperatorAccounts;
use Tests\Feature\Trading\Order\Support\OrderDecisions;
use Tests\Feature\Trading\Order\Support\OrdersAwaitingApproval;
use Tests\Support\Trading\DeterministicBrokerGateway;
use Tests\Support\Trading\DeterministicTradingSessionCalendar;
use Tests\TestCase;
use TradeManeuver\Trading\Application\Order\Command\CancelOrder\CancelOrderCommand;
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
