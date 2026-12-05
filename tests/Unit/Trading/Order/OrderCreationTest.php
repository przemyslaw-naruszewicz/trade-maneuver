<?php

declare(strict_types=1);

namespace Tests\Unit\Trading\Order;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Trading\InvestmentConfiguration\Support\InvestmentConfigurationBuilder;
use Tests\Unit\Trading\Order\Support\OrderBuilder;
use Tests\Unit\Trading\TradeSignal\Support\TradeSignalBuilder;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\ValueObject\AnalyticsApplicationId;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\ValueObject\InvestmentConfigurationId;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\ValueObject\OrderSettings;
use TradeManeuver\Trading\Domain\Order\Enum\OrderDirection;
use TradeManeuver\Trading\Domain\Order\Enum\OrderStatus;
use TradeManeuver\Trading\Domain\Order\Event\OrderCreated;
use TradeManeuver\Trading\Domain\Order\NewOrder;
use TradeManeuver\Trading\Domain\Order\Order;
use TradeManeuver\Trading\Domain\Order\ValueObject\LimitPrice;
use TradeManeuver\Trading\Domain\Order\ValueObject\OrderId;
use TradeManeuver\Trading\Domain\Order\ValueObject\OrderQuantity;
use TradeManeuver\Trading\Domain\TradeSignal\Enum\DeclineReason;
use TradeManeuver\Trading\Domain\TradeSignal\Enum\SignalOutcomeType;
use TradeManeuver\Trading\Domain\TradeSignal\Event\TradeSignalDeclined;
use TradeManeuver\Trading\Domain\TradeSignal\Exception\InvalidTradeSignalStateException;
use TradeManeuver\Trading\Domain\TradeSignal\OrderCreationResult;
use TradeManeuver\Trading\Domain\TradeSignal\ValueObject\Instrument;
use TradeManeuver\Trading\Domain\TradeSignal\ValueObject\Mic;
use TradeManeuver\Trading\Domain\TradeSignal\ValueObject\SignalOutcomeId;
use TradeManeuver\Trading\Domain\TradeSignal\ValueObject\TradeSignalId;

final class OrderCreationTest extends TestCase
{
    public function test_the_order_quantity_is_the_largest_number_of_units_the_order_amount_buys_at_the_limit_price(): void
    {
        // An order amount of 1000.00 EUR buys 98 units at the limit price 10.20 EUR: 98 cost 999.60 EUR, 99 cost 1009.80 EUR.
        $newOrder = self::createAwaitingApproval(LimitPrice::of('10.20', 'EUR'), OrderBuilder::settings('1000.00'));

        $this->assertInstanceOf(NewOrder::class, $newOrder);
        $this->assertSame(98, $newOrder->order->state()->quantity->units());
        $this->assertEquals(new OrderCreated(
            new OrderId(OrderBuilder::ID),
            new TradeSignalId(TradeSignalBuilder::ID),
            new InvestmentConfigurationId(InvestmentConfigurationBuilder::ID),
            OrderStatus::AwaitingApproval,
            OrderDirection::Buy,
            new Instrument('DEMO_A', new Mic('DEMO')),
            LimitPrice::of('10.20', 'EUR'),
            OrderQuantity::of(98),
            OrderBuilder::settings('1000.00'),
            new DateTimeImmutable(OrderBuilder::CREATED_AT),
        ), $newOrder->event);
    }

    public function test_an_order_amount_that_buys_no_unit_at_the_limit_price_creates_no_order(): void
    {
        // An order amount of 1000.00 EUR buys no unit at the limit price 1000.01 EUR.
        $newOrder = self::createAwaitingApproval(LimitPrice::of('1000.01', 'EUR'), OrderBuilder::settings('1000.00'));

        $this->assertNull($newOrder);
    }

    public function test_an_order_amount_that_cannot_buy_one_unit_declines_the_trade_signal_with_order_amount_too_small(): void
    {
        // An order amount of 1000.00 EUR buys no unit at the limit price 1000.01 EUR.
        $tradeSignal = TradeSignalBuilder::received(referencePrice: '1000.01');
        $tradeSignal->releaseEvents();

        $result = $tradeSignal->createOrder(
            new OrderId(OrderBuilder::ID),
            new InvestmentConfigurationId(InvestmentConfigurationBuilder::ID),
            OrderBuilder::settings('1000.00', '0'),
            new SignalOutcomeId(TradeSignalBuilder::OUTCOME_ID),
            new DateTimeImmutable(OrderBuilder::CREATED_AT),
        );

        $this->assertInstanceOf(OrderCreationResult::class, $result);
        $this->assertNull($result->newOrder);
        $this->assertFalse($tradeSignal->awaitsEvaluation());
        $outcome = $tradeSignal->outcome();
        $this->assertNotNull($outcome);
        $this->assertSame(SignalOutcomeType::SignalDeclined, $outcome->type);
        $this->assertSame(DeclineReason::OrderAmountTooSmall, $outcome->reason);
        $this->assertSame(TradeSignalBuilder::OUTCOME_ID, $outcome->id->toString());
        $this->assertSame(OrderBuilder::CREATED_AT, $outcome->occurredAt->format('Y-m-d\TH:i:s.u\Z'));
        $this->assertEquals(new TradeSignalDeclined(
            new TradeSignalId(TradeSignalBuilder::ID),
            new AnalyticsApplicationId('demo-analytics'),
            $outcome,
            DeclineReason::OrderAmountTooSmall,
        ), $result->declined);
    }

    public function test_a_trade_signal_that_passed_evaluation_leads_to_an_order_priced_and_sized_with_a_snapshot_of_the_settings(): void
    {
        $result = TradeSignalBuilder::received(referencePrice: '10.00')->createOrder(
            new OrderId(OrderBuilder::ID),
            new InvestmentConfigurationId(InvestmentConfigurationBuilder::ID),
            OrderBuilder::settings(),
            new SignalOutcomeId(TradeSignalBuilder::OUTCOME_ID),
            new DateTimeImmutable(OrderBuilder::CREATED_AT),
        );

        $this->assertInstanceOf(OrderCreationResult::class, $result);
        $this->assertNull($result->declined);
        $this->assertNotNull($result->newOrder);
        $order = $result->newOrder->order;
        $this->assertSame(OrderBuilder::ID, $order->id()->toString());
        $state = $order->state();
        $this->assertSame(TradeSignalBuilder::ID, $state->tradeSignalId->toString());
        $this->assertSame(InvestmentConfigurationBuilder::ID, $state->investmentConfigurationId->toString());
        $this->assertSame('DEMO_A', $state->instrument->symbol());
        $this->assertSame('DEMO', $state->instrument->mic()->code());
        $this->assertSame('10.20', $state->limitPrice->amount());
        $this->assertSame('EUR', $state->limitPrice->currencyCode());
        $this->assertSame(98, $state->quantity->units());
        $this->assertEquals(OrderBuilder::settings(), $state->settings);
        $this->assertSame(OrderBuilder::CREATED_AT, $state->createdAt->format('Y-m-d\TH:i:s.u\Z'));

        $event = $result->newOrder->event;
        $this->assertSame(OrderBuilder::ID, $event->id->toString());
        $this->assertSame($state->tradeSignalId, $event->tradeSignalId);
        $this->assertSame($state->investmentConfigurationId, $event->investmentConfigurationId);
        $this->assertSame($state->instrument, $event->instrument);
        $this->assertSame($state->limitPrice, $event->limitPrice);
        $this->assertSame($state->quantity, $event->quantity);
        $this->assertSame($state->settings, $event->settings);
        $this->assertSame($state->createdAt, $event->createdAt);
    }

    public function test_creating_the_order_leaves_the_trade_signal_without_a_signal_outcome(): void
    {
        $tradeSignal = TradeSignalBuilder::received(referencePrice: '1000.00');
        $tradeSignal->releaseEvents();

        $result = $tradeSignal->createOrder(
            new OrderId(OrderBuilder::ID),
            new InvestmentConfigurationId(InvestmentConfigurationBuilder::ID),
            OrderBuilder::settings('1000.00', '0'),
            new SignalOutcomeId(TradeSignalBuilder::OUTCOME_ID),
            new DateTimeImmutable(OrderBuilder::CREATED_AT),
        );

        $this->assertInstanceOf(OrderCreationResult::class, $result);
        $this->assertNull($result->declined);
        $this->assertSame(1, $result->newOrder?->order->state()->quantity->units());
        $this->assertTrue($tradeSignal->awaitsEvaluation());
    }

    public function test_a_trade_signal_with_a_signal_outcome_leads_to_no_order(): void
    {
        $tradeSignal = TradeSignalBuilder::rejected();

        $this->expectException(InvalidTradeSignalStateException::class);

        $tradeSignal->createOrder(
            new OrderId(OrderBuilder::ID),
            new InvestmentConfigurationId(InvestmentConfigurationBuilder::ID),
            OrderBuilder::settings(),
            new SignalOutcomeId(TradeSignalBuilder::OUTCOME_ID),
            new DateTimeImmutable(OrderBuilder::CREATED_AT),
        );
    }

    private static function createAwaitingApproval(LimitPrice $limitPrice, OrderSettings $settings): ?object
    {
        return Order::createAwaitingApproval(
            new OrderId(OrderBuilder::ID),
            new TradeSignalId(TradeSignalBuilder::ID),
            new InvestmentConfigurationId(InvestmentConfigurationBuilder::ID),
            new Instrument('DEMO_A', new Mic('DEMO')),
            $limitPrice,
            $settings,
            new DateTimeImmutable(OrderBuilder::CREATED_AT),
        );
    }
}
