<?php

declare(strict_types=1);

namespace Tests\Behat\Trading;

use Behat\Behat\Context\Context;
use Behat\Behat\Hook\Scope\BeforeScenarioScope;
use Behat\Hook\BeforeScenario;
use Behat\Step\Given;
use Behat\Step\Then;
use Behat\Step\When;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Assert;
use stdClass;
use Tests\Support\Trading\TradeSignalMessageBuilder;
use TradeManeuver\Trading\Application\Order\Command\CancelOrder\CancelOrderCommand;
use TradeManeuver\Trading\Application\Port\CommandBusInterface;

/**
 * The cancellation of orders: the operator's, through its application command and the queued cancellation request to
 * the deterministic broker gateway of TradeSignalIntakeContext, and the one the broker gateway makes on its own and
 * reports through the command bus.
 */
final class OrderCancellationContext implements Context
{
    private const string OPERATOR_ID = '019a5a6e-0000-7000-8000-0000000000d1';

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

    #[Given('the broker fills every order for the instrument :symbol by :units units and then cancels the remainder on its own')]
    public function theBrokerFillsEveryOrderAndThenCancelsTheRemainderOnItsOwn(string $symbol, int $units): void
    {
        $this->intake->brokerGateway()->fillPartlyThenCancelOnItsOwn($symbol, $units);
    }

    #[When('the operator cancels the order of the trade signal :alias')]
    public function theOperatorCancelsTheOrder(string $alias): void
    {
        $this->intake->application()->make(CommandBusInterface::class)
            ->dispatch(new CancelOrderCommand((string) $this->orderOf($alias)->id, self::OPERATOR_ID));
    }

    /**
     * Runs one job of the PostgreSQL job queue: the cancellation request that the operator's cancellation queued.
     */
    #[When('Trade Maneuver requests the cancellation of the order of the trade signal :alias')]
    public function tradeManeuverRequestsTheCancellation(string $alias): void
    {
        Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0]);
        Assert::assertSame(0, DB::table('failed_jobs')->count(), 'The cancellation request of the order of the trade signal "'.$alias.'" was expected not to fail.');
    }

    #[When('the broker reports the cancellations it made on its own')]
    public function theBrokerReportsTheCancellationsItMadeOnItsOwn(): void
    {
        $this->intake->brokerGateway()->deliverCancellationsOnItsOwn($this->intake->application()->make(CommandBusInterface::class));
    }

    #[Then('the order of the trade signal :alias is cancelling for the operator with the executed quantity :executedQuantity of :quantity')]
    public function theOrderIsCancellingForTheOperator(string $alias, int $executedQuantity, int $quantity): void
    {
        $order = $this->orderOf($alias);
        Assert::assertSame('cancelling', $order->status);
        Assert::assertSame('operator', $order->cancellation_reason);
        Assert::assertSame($executedQuantity, $order->executed_quantity);
        Assert::assertSame($quantity, $order->quantity);
        Assert::assertNull($order->ended_at);
    }

    #[Then('the order of the trade signal :alias is cancelled by the operator with the executed quantity :executedQuantity of :quantity')]
    public function theOrderIsCancelledByTheOperator(string $alias, int $executedQuantity, int $quantity): void
    {
        $order = $this->theOrderIsCancelled($alias, $executedQuantity, $quantity);
        // Only an order cancelled at the broker keeps the reason; an approved one never reached it.
        Assert::assertSame($order->broker_order_id === null ? null : 'operator', $order->cancellation_reason);
    }

    #[Then('the order of the trade signal :alias is cancelled by the broker with the executed quantity :executedQuantity of :quantity')]
    public function theOrderIsCancelledByTheBroker(string $alias, int $executedQuantity, int $quantity): void
    {
        $order = $this->theOrderIsCancelled($alias, $executedQuantity, $quantity);
        Assert::assertNull($order->cancellation_reason, 'Trade Maneuver was expected not to have asked for the cancellation.');
        Assert::assertSame('DEMO-BROKER-ORDER-1', $order->broker_order_id);
    }

    #[Then('the cancellation of the order of the trade signal :alias is audited as the operator\'s :action')]
    public function theCancellationIsAuditedAsTheOperators(string $alias, string $action): void
    {
        $audit = DB::table('trading_audit_records')->where('entity_type', 'order')->where('entity_id', $this->orderOf($alias)->id)->where('action', $action)->sole();
        Assert::assertSame('operator:'.self::OPERATOR_ID, $audit->actor);
        Assert::assertSame('2026-11-09 11:00:00+00', $audit->occurred_at);
    }

    #[Then('the broker received no cancellation request')]
    public function theBrokerReceivedNoCancellationRequest(): void
    {
        Assert::assertSame([], $this->intake->brokerGateway()->cancellationRequests());
    }

    #[Then('the trade signal :alias ends with one OrderCancelled outcome with the executed quantity :executedQuantity')]
    public function theTradeSignalEndsWithOneOrderCancelledOutcome(string $alias, int $executedQuantity): void
    {
        $payload = $this->execution->onlyOutcomeOf($alias);
        Assert::assertSame('OrderCancelled', $payload['outcome']);
        Assert::assertSame($executedQuantity, $payload['executedQuantity']);
        Assert::assertArrayNotHasKey('reason', $payload);
        Assert::assertArrayNotHasKey('violations', $payload);
    }

    private function theOrderIsCancelled(string $alias, int $executedQuantity, int $quantity): stdClass
    {
        $order = $this->orderOf($alias);
        Assert::assertSame('cancelled', $order->status);
        Assert::assertSame($executedQuantity === 0 ? 'none' : 'partial', $order->execution_progress);
        Assert::assertSame($executedQuantity, $order->executed_quantity);
        Assert::assertSame($quantity, $order->quantity);
        Assert::assertSame('2026-11-09 11:00:00+00', $order->ended_at);

        return $order;
    }

    private function orderOf(string $alias): stdClass
    {
        return DB::table('trading_orders')->where('trade_signal_id', TradeSignalMessageBuilder::idFor($alias))->sole();
    }
}
