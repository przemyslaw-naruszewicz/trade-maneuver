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
use Tests\Support\Trading\TradeSignalMessageBuilder;
use TradeManeuver\Trading\Application\Port\CommandBusInterface;
use TradeManeuver\Trading\Domain\Order\Enum\OrderDirection;

/**
 * The submission of approved orders to the broker and their execution there, through the queued submission and the
 * fills that the deterministic broker gateway of TradeSignalIntakeContext reports through the command bus.
 */
final class OrderExecutionContext implements Context
{
    private TradeSignalIntakeContext $intake;

    #[BeforeScenario]
    public function gatherContexts(BeforeScenarioScope $scope): void
    {
        $environment = $scope->getEnvironment();
        assert(method_exists($environment, 'getContext'));
        $this->intake = $environment->getContext(TradeSignalIntakeContext::class);
    }

    #[Given('the broker fills every order for the instrument :symbol completely')]
    public function theBrokerFillsEveryOrderCompletely(string $symbol): void
    {
        $this->intake->brokerGateway()->fillCompletely($symbol);
    }

    /**
     * Runs one job of the PostgreSQL job queue: the submission that the approval queued.
     */
    #[When('Trade Maneuver submits the order of the trade signal :alias')]
    public function tradeManeuverSubmitsTheOrder(string $alias): void
    {
        Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0]);
        Assert::assertSame(0, DB::table('failed_jobs')->count(), 'The submission of the order of the trade signal "'.$alias.'" was expected not to fail.');
    }

    #[When('the broker reports the fills of its orders')]
    public function theBrokerReportsTheFills(): void
    {
        $this->intake->brokerGateway()->deliverFills($this->intake->application()->make(CommandBusInterface::class));
    }

    #[Then('the broker received one limit buy order for :quantity units of :symbol at the limit price :limitPrice EUR')]
    public function theBrokerReceivedOneOrder(int $quantity, string $symbol, string $limitPrice): void
    {
        $submissions = $this->intake->brokerGateway()->submissions();
        Assert::assertCount(1, $submissions, 'Expected exactly one submission to the broker.');
        $submission = $submissions[0];
        Assert::assertSame(OrderDirection::Buy, $submission->direction);
        Assert::assertSame($quantity, $submission->quantity->units());
        Assert::assertSame($symbol, $submission->instrument->symbol());
        Assert::assertSame($limitPrice, $submission->limitPrice->amount());
        Assert::assertSame('EUR', $submission->limitPrice->currencyCode());
        Assert::assertSame('DEMO-ACCOUNT-1', $submission->brokerageAccount->identifier());
    }

    #[Then('the order of the trade signal :alias is filled with the executed quantity :executedQuantity of :quantity')]
    public function theOrderIsFilled(string $alias, int $executedQuantity, int $quantity): void
    {
        $order = DB::table('trading_orders')->where('trade_signal_id', TradeSignalMessageBuilder::idFor($alias))->sole();
        Assert::assertSame('filled', $order->status);
        Assert::assertSame('complete', $order->execution_progress);
        Assert::assertSame($executedQuantity, $order->executed_quantity);
        Assert::assertSame($quantity, $order->quantity);
        Assert::assertSame('2026-11-09 11:00:00+00', $order->ended_at);
        Assert::assertSame('DEMO-BROKER-ORDER-1', $order->broker_order_id);
    }

    #[Then('the trade signal :alias ends with one OrderFilled outcome with the executed quantity :executedQuantity')]
    public function theTradeSignalEndsWithOneOrderFilledOutcome(string $alias, int $executedQuantity): void
    {
        $payloads = DB::table('trading_outbox_messages')->whereRaw("payload->>'signalId' = ?", [TradeSignalMessageBuilder::idFor($alias)])->pluck('payload');
        Assert::assertCount(1, $payloads, 'Expected exactly one signal outcome in the outbox.');
        $payload = json_decode((string) $payloads[0], true, 512, JSON_THROW_ON_ERROR);
        Assert::assertSame('tm.signal-outcome.v1', $payload['type']);
        Assert::assertSame('OrderFilled', $payload['outcome']);
        Assert::assertSame($executedQuantity, $payload['executedQuantity']);
        Assert::assertArrayNotHasKey('reason', $payload);
        Assert::assertArrayNotHasKey('violations', $payload);
    }
}
