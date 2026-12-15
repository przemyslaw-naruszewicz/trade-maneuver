<?php

declare(strict_types=1);

namespace Tests\Behat\Trading;

use Behat\Behat\Context\Context;
use Behat\Behat\Hook\Scope\BeforeScenarioScope;
use Behat\Hook\BeforeScenario;
use Behat\Step\Then;
use Behat\Step\When;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Assert;
use Tests\Support\Trading\TradeSignalMessageBuilder;
use TradeManeuver\Trading\Application\Port\CommandBusInterface;

/**
 * The end of signal validity: the scheduled time event that lapses the orders not yet submitted and asks the
 * deterministic broker gateway of TradeSignalIntakeContext to cancel the open ones, and the cancellations that the
 * broker gateway then confirms through the command bus.
 */
final class SignalValidityEndContext implements Context
{
    private TradeSignalIntakeContext $intake;

    private OrderExecutionContext $execution;

    #[BeforeScenario]
    public function gatherContexts(BeforeScenarioScope $scope): void
    {
        $environment = $scope->getEnvironment();
        assert(method_exists($environment, 'getContext'));
        $this->intake = $environment->getContext(TradeSignalIntakeContext::class);
        $this->execution = $environment->getContext(OrderExecutionContext::class);
    }

    /**
     * Runs the scheduled event at the time of the scenario, as the scheduler would.
     */
    #[When('the scheduled time event "signal validity ends" runs')]
    public function theScheduledTimeEventSignalValidityEndsRuns(): void
    {
        $application = $this->intake->application();
        foreach ($application->make(Schedule::class)->events() as $event) {
            if ($event->description === 'trading:signal-validity-ends') {
                $event->run($application);

                return;
            }
        }
        Assert::fail('The scheduled time event "signal validity ends" was expected in the schedule.');
    }

    #[When('the broker confirms the cancellations of its orders')]
    public function theBrokerConfirmsTheCancellations(): void
    {
        $this->intake->brokerGateway()->confirmCancellations($this->intake->application()->make(CommandBusInterface::class));
    }

    #[Then('the order of the trade signal :alias is lapsed')]
    public function theOrderIsLapsed(string $alias): void
    {
        $order = $this->orderOf($alias);
        Assert::assertSame('lapsed', $order->status);
        Assert::assertSame('none', $order->execution_progress);
        Assert::assertSame(0, $order->executed_quantity);
        Assert::assertNull($order->broker_order_id);
        Assert::assertSame('2026-11-10 16:00:00+00', $order->ended_at);
    }

    #[Then('the order of the trade signal :alias is cancelling with the executed quantity :executedQuantity of :quantity')]
    public function theOrderIsCancelling(string $alias, int $executedQuantity, int $quantity): void
    {
        $order = $this->orderOf($alias);
        Assert::assertSame('cancelling', $order->status);
        Assert::assertSame('end_of_signal_validity', $order->cancellation_reason);
        Assert::assertSame($executedQuantity, $order->executed_quantity);
        Assert::assertSame($quantity, $order->quantity);
        Assert::assertNull($order->ended_at);
    }

    #[Then('the broker received a request to cancel the order of the trade signal :alias')]
    public function theBrokerReceivedACancellationRequest(string $alias): void
    {
        $requests = [];
        foreach ($this->intake->brokerGateway()->cancellationRequests() as $clientOrderId) {
            $requests[] = $clientOrderId->toString();
        }
        Assert::assertSame(['tm-'.$this->orderOf($alias)->id], $requests);
    }

    #[Then('the order of the trade signal :alias is expired with the executed quantity :executedQuantity of :quantity')]
    public function theOrderIsExpired(string $alias, int $executedQuantity, int $quantity): void
    {
        $order = $this->orderOf($alias);
        Assert::assertSame('expired', $order->status);
        Assert::assertSame('end_of_signal_validity', $order->cancellation_reason);
        Assert::assertSame($executedQuantity === 0 ? 'none' : 'partial', $order->execution_progress);
        Assert::assertSame($executedQuantity, $order->executed_quantity);
        Assert::assertSame($quantity, $order->quantity);
        Assert::assertSame('2026-11-10 16:00:00+00', $order->ended_at);
    }

    #[Then('the order of the trade signal :alias is filled while cancelling with the executed quantity :executedQuantity of :quantity')]
    public function theOrderIsFilledWhileCancelling(string $alias, int $executedQuantity, int $quantity): void
    {
        $order = $this->orderOf($alias);
        Assert::assertSame('filled', $order->status);
        Assert::assertSame('end_of_signal_validity', $order->cancellation_reason);
        Assert::assertSame('complete', $order->execution_progress);
        Assert::assertSame($executedQuantity, $order->executed_quantity);
        Assert::assertSame($quantity, $order->quantity);
        Assert::assertSame('2026-11-10 16:00:00+00', $order->ended_at);
    }

    #[Then('the trade signal :alias ends with one OrderExpired outcome with the executed quantity :executedQuantity')]
    public function theTradeSignalEndsWithOneOrderExpiredOutcome(string $alias, int $executedQuantity): void
    {
        $payload = $this->execution->onlyOutcomeOf($alias);
        Assert::assertSame('OrderExpired', $payload['outcome']);
        Assert::assertSame($executedQuantity, $payload['executedQuantity']);
        Assert::assertArrayNotHasKey('reason', $payload);
        Assert::assertArrayNotHasKey('violations', $payload);
    }

    private function orderOf(string $alias): \stdClass
    {
        return DB::table('trading_orders')->where('trade_signal_id', TradeSignalMessageBuilder::idFor($alias))->sole();
    }
}
