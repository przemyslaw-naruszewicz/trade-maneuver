<?php

declare(strict_types=1);

namespace Tests\Behat\Trading;

use Behat\Behat\Context\Context;
use Behat\Behat\Hook\Scope\BeforeScenarioScope;
use Behat\Hook\BeforeScenario;
use Behat\Step\Given;
use Behat\Step\Then;
use Behat\Step\When;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Assert;
use Tests\Support\Trading\TradeSignalMessageBuilder;
use TradeManeuver\Trading\Application\Port\CommandBusInterface;

/**
 * The submission of approved orders to the broker and their execution there, through the queued submission and the
 * fills that the deterministic broker gateway of TradeSignalIntakeContext reports through the command bus, completely
 * or in parts, or its rejection of the orders it refuses. A submission whose response is lost is resolved by the
 * scheduled step that queries the order's status. The trading sessions are those of the deterministic trading
 * session calendar of TradeSignalIntakeContext.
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

    #[Given('the broker fills every order for the instrument :symbol in parts of :first and :second units')]
    public function theBrokerFillsEveryOrderInParts(string $symbol, int $first, int $second): void
    {
        $this->intake->brokerGateway()->fillInParts($symbol, $first, $second);
    }

    #[Given('the broker rejects every order for the instrument :symbol')]
    public function theBrokerRejectsEveryOrder(string $symbol): void
    {
        $this->intake->brokerGateway()->rejectOrders($symbol);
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

    #[Given('the only trading session of the exchange :mic opens at :opensAt and closes at :closesAt')]
    public function theOnlyTradingSessionOpensAndCloses(string $mic, string $opensAt, string $closesAt): void
    {
        $this->intake->tradingSessionCalendar()->listSession($mic, CarbonImmutable::parse($opensAt), CarbonImmutable::parse($closesAt));
    }

    /**
     * Runs the scheduled event at the time of the scenario, as the scheduler would.
     */
    #[When('the scheduled time event "a trading session opens" runs')]
    public function theScheduledTimeEventATradingSessionOpensRuns(): void
    {
        $application = $this->intake->application();
        foreach ($application->make(Schedule::class)->events() as $event) {
            if ($event->description === 'trading:trading-session-opens') {
                $event->run($application);

                return;
            }
        }
        Assert::fail('The scheduled time event "a trading session opens" was expected in the schedule.');
    }

    #[Given('the broker accepts the next order but its response to the submission is lost')]
    public function theBrokerLosesTheNextSubmissionResponse(): void
    {
        $this->intake->brokerGateway()->loseNextSubmissionResponses(1);
    }

    /**
     * Runs the scheduled step at the time of the scenario, as the scheduler would.
     */
    #[When('the scheduled step "uncertain submissions are resolved" runs')]
    public function theScheduledStepUncertainSubmissionsAreResolvedRuns(): void
    {
        $application = $this->intake->application();
        foreach ($application->make(Schedule::class)->events() as $event) {
            if ($event->description === 'trading:uncertain-submission-resolution') {
                $event->run($application);

                return;
            }
        }
        Assert::fail('The scheduled step "uncertain submissions are resolved" was expected in the schedule.');
    }

    #[Then('the order of the trade signal :alias is submitting')]
    public function theOrderIsSubmitting(string $alias): void
    {
        $order = DB::table('trading_orders')->where('trade_signal_id', TradeSignalMessageBuilder::idFor($alias))->sole();
        Assert::assertSame('submitting', $order->status);
        Assert::assertNull($order->broker_order_id);
    }

    #[Then('the broker received one status query for the order of the trade signal :alias')]
    public function theBrokerReceivedOneStatusQuery(string $alias): void
    {
        $orderId = DB::table('trading_orders')->where('trade_signal_id', TradeSignalMessageBuilder::idFor($alias))->value('id');
        $queries = [];
        foreach ($this->intake->brokerGateway()->statusQueries() as $clientOrderId) {
            $queries[] = $clientOrderId->toString();
        }
        Assert::assertSame(['tm-'.$orderId], $queries);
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
        Assert::assertSame($quantity, $submission->quantity->units());
        Assert::assertSame($symbol, $submission->instrument->symbol());
        Assert::assertSame($limitPrice, $submission->limitPrice->amount());
        Assert::assertSame('EUR', $submission->limitPrice->currencyCode());
        Assert::assertSame('DEMO-ACCOUNT-1', $submission->brokerageAccount->identifier());
    }

    #[Then('the broker received no order')]
    public function theBrokerReceivedNoOrder(): void
    {
        Assert::assertCount(0, $this->intake->brokerGateway()->submissions(), 'Expected no submission to the broker.');
    }

    #[Then('the order of the trade signal :alias stays approved')]
    public function theOrderStaysApproved(string $alias): void
    {
        $order = DB::table('trading_orders')->where('trade_signal_id', TradeSignalMessageBuilder::idFor($alias))->sole();
        Assert::assertSame('approved', $order->status);
        Assert::assertSame('none', $order->execution_progress);
        Assert::assertNull($order->broker_order_id);
        Assert::assertSame(0, DB::table('trading_audit_records')->where('entity_id', $order->id)->where('action', 'submission_started')->count(), 'No submission was expected to start.');
    }

    #[Then('the order of the trade signal :alias is open at the broker with no execution progress')]
    public function theOrderIsOpenWithNoExecutionProgress(string $alias): void
    {
        $order = DB::table('trading_orders')->where('trade_signal_id', TradeSignalMessageBuilder::idFor($alias))->sole();
        Assert::assertSame('open', $order->status);
        Assert::assertSame('none', $order->execution_progress);
        Assert::assertSame(0, $order->executed_quantity);
        Assert::assertSame('DEMO-BROKER-ORDER-1', $order->broker_order_id);
        Assert::assertNull($order->ended_at);
    }

    #[Then('the order of the trade signal :alias is filled with the executed quantity :executedQuantity of :quantity')]
    public function theOrderIsFilled(string $alias, int $executedQuantity, int $quantity): void
    {
        $this->theOrderIsFilledAt($alias, $executedQuantity, $quantity, '2026-11-09T11:00:00Z');
    }

    #[Then('the order of the trade signal :alias is filled with the executed quantity :executedQuantity of :quantity at :endedAt')]
    public function theOrderIsFilledAt(string $alias, int $executedQuantity, int $quantity, string $endedAt): void
    {
        $order = DB::table('trading_orders')->where('trade_signal_id', TradeSignalMessageBuilder::idFor($alias))->sole();
        Assert::assertSame('filled', $order->status);
        Assert::assertSame('complete', $order->execution_progress);
        Assert::assertSame($executedQuantity, $order->executed_quantity);
        Assert::assertSame($quantity, $order->quantity);
        Assert::assertSame(CarbonImmutable::parse($endedAt)->format('Y-m-d H:i:s').'+00', $order->ended_at);
        Assert::assertSame('DEMO-BROKER-ORDER-1', $order->broker_order_id);
    }

    #[Then('the order of the trade signal :alias is open with partial execution progress and the executed quantity :executedQuantity of :quantity')]
    public function theOrderIsPartlyFilled(string $alias, int $executedQuantity, int $quantity): void
    {
        $order = DB::table('trading_orders')->where('trade_signal_id', TradeSignalMessageBuilder::idFor($alias))->sole();
        Assert::assertSame('open', $order->status);
        Assert::assertSame('partial', $order->execution_progress);
        Assert::assertSame($executedQuantity, $order->executed_quantity);
        Assert::assertSame($quantity, $order->quantity);
        Assert::assertNull($order->ended_at);
    }

    #[Then('the order of the trade signal :alias is rejected')]
    public function theOrderIsRejected(string $alias): void
    {
        $order = DB::table('trading_orders')->where('trade_signal_id', TradeSignalMessageBuilder::idFor($alias))->sole();
        Assert::assertSame('rejected', $order->status);
        Assert::assertSame('none', $order->execution_progress);
        Assert::assertSame(0, $order->executed_quantity);
        Assert::assertSame('2026-11-09 11:00:00+00', $order->ended_at);
        Assert::assertNull($order->broker_order_id);
    }

    #[Then('the trade signal :alias ends with one OrderRejected outcome')]
    public function theTradeSignalEndsWithOneOrderRejectedOutcome(string $alias): void
    {
        $payload = $this->onlyOutcomeOf($alias);
        Assert::assertSame('OrderRejected', $payload['outcome']);
        Assert::assertArrayNotHasKey('executedQuantity', $payload);
        Assert::assertArrayNotHasKey('reason', $payload);
        Assert::assertArrayNotHasKey('violations', $payload);
    }

    #[Then('the trade signal :alias ends with one OrderFilled outcome with the executed quantity :executedQuantity')]
    public function theTradeSignalEndsWithOneOrderFilledOutcome(string $alias, int $executedQuantity): void
    {
        $payload = $this->onlyOutcomeOf($alias);
        Assert::assertSame('OrderFilled', $payload['outcome']);
        Assert::assertSame($executedQuantity, $payload['executedQuantity']);
        Assert::assertArrayNotHasKey('reason', $payload);
        Assert::assertArrayNotHasKey('violations', $payload);
    }

    /**
     * @return array<string, mixed> the payload of the only signal outcome of the trade signal in the outbox
     */
    public function onlyOutcomeOf(string $alias): array
    {
        $payloads = DB::table('trading_outbox_messages')->whereRaw("payload->>'signalId' = ?", [TradeSignalMessageBuilder::idFor($alias)])->pluck('payload');
        Assert::assertCount(1, $payloads, 'Expected exactly one signal outcome in the outbox.');
        $payload = json_decode((string) $payloads[0], true, 512, JSON_THROW_ON_ERROR);
        Assert::assertIsArray($payload);
        Assert::assertSame('tm.signal-outcome.v1', $payload['type']);

        return $payload;
    }
}
