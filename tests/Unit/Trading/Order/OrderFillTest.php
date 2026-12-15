<?php

declare(strict_types=1);

namespace Tests\Unit\Trading\Order;

use Closure;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Trading\Order\Support\OrderBuilder;
use Tests\Unit\Trading\Support\TestDomainEventRecorder;
use Tests\Unit\Trading\TradeSignal\Support\TradeSignalBuilder;
use TradeManeuver\Trading\Domain\Order\Enum\ExecutionProgress;
use TradeManeuver\Trading\Domain\Order\Enum\OrderStatus;
use TradeManeuver\Trading\Domain\Order\Event\OrderFilled;
use TradeManeuver\Trading\Domain\Order\Event\OrderPartlyFilled;
use TradeManeuver\Trading\Domain\Order\Exception\InvalidOrderTransitionException;
use TradeManeuver\Trading\Domain\Order\Exception\InvalidOrderValueException;
use TradeManeuver\Trading\Domain\Order\Order;
use TradeManeuver\Trading\Domain\Order\ValueObject\ExecutedQuantity;

/**
 * The executed quantity that the broker reports for an open order: a fill of part of the quantity makes the execution
 * progress partial and keeps the order open, a fill of the entire quantity completes the execution progress and ends the
 * order as filled, and a report already recorded changes nothing.
 */
final class OrderFillTest extends TestCase
{
    private const string FILLED_AT = '2026-11-09T11:05:00.750000Z';

    public function test_a_fill_of_the_entire_quantity_completes_the_execution_progress_and_ends_the_order_as_filled(): void
    {
        $order = OrderBuilder::open();
        $recorder = new TestDomainEventRecorder;

        $changed = $order->recordFill(ExecutedQuantity::of(95), new DateTimeImmutable(self::FILLED_AT), $recorder);

        $this->assertTrue($changed);
        $state = $order->state();
        $this->assertSame(OrderStatus::Filled, $state->status);
        $this->assertSame(ExecutionProgress::Complete, $state->executionProgress);
        $this->assertSame(95, $state->executedQuantity->units());
        $this->assertSame(self::FILLED_AT, $state->endedAt?->format('Y-m-d\TH:i:s.u\Z'));
        $this->assertSame(OrderBuilder::BROKER_ORDER_ID, $state->brokerOrderId?->toString());
        $events = $recorder->events();
        $this->assertCount(1, $events);
        $event = $events[0];
        $this->assertInstanceOf(OrderFilled::class, $event);
        $this->assertSame(OrderBuilder::ID, $event->id->toString());
        $this->assertSame(TradeSignalBuilder::ID, $event->tradeSignalId->toString());
        $this->assertSame('tm-'.OrderBuilder::ID, $event->clientOrderId->toString());
        $this->assertSame(OrderBuilder::BROKER_ORDER_ID, $event->brokerOrderId->toString());
        $this->assertSame(95, $event->executedQuantity->units());
        $this->assertSame(self::FILLED_AT, $event->filledAt->format('Y-m-d\TH:i:s.u\Z'));
    }

    public function test_a_fill_that_is_reported_again_changes_nothing_and_records_nothing(): void
    {
        $order = OrderBuilder::open();
        $order->recordFill(ExecutedQuantity::of(95), new DateTimeImmutable(self::FILLED_AT), new TestDomainEventRecorder);
        $filled = $order->state();
        $recorder = new TestDomainEventRecorder;

        $changed = $order->recordFill(ExecutedQuantity::of(95), new DateTimeImmutable('2026-11-09T11:06:00Z'), $recorder);

        $this->assertFalse($changed);
        $this->assertEquals($filled, $order->state());
        $this->assertSame(95, $order->state()->executedQuantity->units());
        $this->assertSame([], $recorder->events());
    }

    public function test_a_report_of_no_executed_units_changes_nothing(): void
    {
        $order = OrderBuilder::open();
        $before = $order->state();
        $recorder = new TestDomainEventRecorder;

        $changed = $order->recordFill(ExecutedQuantity::none(), new DateTimeImmutable(self::FILLED_AT), $recorder);

        $this->assertFalse($changed);
        $this->assertEquals($before, $order->state());
        $this->assertSame([], $recorder->events());
    }

    public function test_the_executed_quantity_never_exceeds_the_order_quantity(): void
    {
        $order = OrderBuilder::open();
        $before = $order->state();
        $recorder = new TestDomainEventRecorder;

        try {
            $order->recordFill(ExecutedQuantity::of(96), new DateTimeImmutable(self::FILLED_AT), $recorder);
            $this->fail('An executed quantity above the order quantity was expected to be refused.');
        } catch (InvalidOrderValueException $refusal) {
            $this->assertSame(sprintf('The executed quantity 96 exceeds the quantity 95 of the order "%s".', OrderBuilder::ID), $refusal->getMessage());
        }

        $this->assertEquals($before, $order->state());
        $this->assertSame([], $recorder->events());
    }

    public function test_a_fill_of_part_of_the_quantity_makes_the_execution_progress_partial_and_keeps_the_order_open(): void
    {
        $order = OrderBuilder::open();
        $recorder = new TestDomainEventRecorder;

        $changed = $order->recordFill(ExecutedQuantity::of(40), new DateTimeImmutable(self::FILLED_AT), $recorder);

        $this->assertTrue($changed);
        $state = $order->state();
        $this->assertSame(OrderStatus::Open, $state->status);
        $this->assertSame(ExecutionProgress::Partial, $state->executionProgress);
        $this->assertSame(40, $state->executedQuantity->units());
        $this->assertNull($state->endedAt, 'A partly filled order stays open.');
        $this->assertSame(OrderBuilder::BROKER_ORDER_ID, $state->brokerOrderId?->toString());
        $events = $recorder->events();
        $this->assertCount(1, $events);
        $event = $events[0];
        $this->assertInstanceOf(OrderPartlyFilled::class, $event);
        $this->assertSame(OrderBuilder::ID, $event->id->toString());
        $this->assertSame(TradeSignalBuilder::ID, $event->tradeSignalId->toString());
        $this->assertSame('tm-'.OrderBuilder::ID, $event->clientOrderId->toString());
        $this->assertSame(OrderBuilder::BROKER_ORDER_ID, $event->brokerOrderId->toString());
        $this->assertSame(40, $event->executedQuantity->units());
        $this->assertSame(self::FILLED_AT, $event->filledAt->format('Y-m-d\TH:i:s.u\Z'));
    }

    public function test_a_later_fill_of_part_of_the_rest_raises_the_executed_quantity_and_keeps_the_order_open(): void
    {
        $order = OrderBuilder::open();
        $order->recordFill(ExecutedQuantity::of(40), new DateTimeImmutable(self::FILLED_AT), new TestDomainEventRecorder);
        $recorder = new TestDomainEventRecorder;

        $changed = $order->recordFill(ExecutedQuantity::of(60), new DateTimeImmutable('2026-11-09T11:06:00Z'), $recorder);

        $this->assertTrue($changed);
        $state = $order->state();
        $this->assertSame(OrderStatus::Open, $state->status);
        $this->assertSame(ExecutionProgress::Partial, $state->executionProgress);
        $this->assertSame(60, $state->executedQuantity->units());
        $events = $recorder->events();
        $this->assertCount(1, $events);
        $this->assertInstanceOf(OrderPartlyFilled::class, $events[0]);
        $this->assertSame(60, $events[0]->executedQuantity->units());
    }

    public function test_a_later_fill_of_the_rest_completes_the_execution_progress_and_ends_the_order_as_filled(): void
    {
        $order = OrderBuilder::open();
        $order->recordFill(ExecutedQuantity::of(40), new DateTimeImmutable(self::FILLED_AT), new TestDomainEventRecorder);
        $recorder = new TestDomainEventRecorder;

        $changed = $order->recordFill(ExecutedQuantity::of(95), new DateTimeImmutable('2026-11-09T11:06:00Z'), $recorder);

        $this->assertTrue($changed);
        $state = $order->state();
        $this->assertSame(OrderStatus::Filled, $state->status);
        $this->assertSame(ExecutionProgress::Complete, $state->executionProgress);
        $this->assertSame(95, $state->executedQuantity->units());
        $this->assertSame('2026-11-09T11:06:00.000000Z', $state->endedAt?->format('Y-m-d\TH:i:s.u\Z'));
        $events = $recorder->events();
        $this->assertCount(1, $events);
        $this->assertInstanceOf(OrderFilled::class, $events[0]);
        $this->assertSame(95, $events[0]->executedQuantity->units());
    }

    public function test_a_report_below_the_executed_quantity_of_a_partly_filled_order_changes_nothing(): void
    {
        $order = OrderBuilder::open();
        $order->recordFill(ExecutedQuantity::of(60), new DateTimeImmutable(self::FILLED_AT), new TestDomainEventRecorder);
        $partlyFilled = $order->state();
        $recorder = new TestDomainEventRecorder;

        $changed = $order->recordFill(ExecutedQuantity::of(40), new DateTimeImmutable('2026-11-09T11:06:00Z'), $recorder);

        $this->assertFalse($changed);
        $this->assertEquals($partlyFilled, $order->state());
        $this->assertSame(60, $order->state()->executedQuantity->units());
        $this->assertSame([], $recorder->events());
    }

    /**
     * @return iterable<string, array{Closure(): Order}>
     */
    public static function ordersThatAreNotOpen(): iterable
    {
        yield 'approved' => [static fn (): Order => OrderBuilder::approved()];
        yield 'submitting' => [static fn (): Order => OrderBuilder::submitting()];
        yield 'refused by the operator' => [static fn (): Order => OrderBuilder::refused()];
        yield 'rejected' => [static fn (): Order => OrderBuilder::rejected()];
        yield 'lapsed' => [static function (): Order {
            $order = OrderBuilder::approved();
            $order->endSignalValidity(new DateTimeImmutable(TradeSignalBuilder::VALID_UNTIL), new DateTimeImmutable(TradeSignalBuilder::VALID_UNTIL), new TestDomainEventRecorder);

            return $order;
        }];
    }

    /**
     * @param  Closure(): Order  $order
     */
    #[DataProvider('ordersThatAreNotOpen')]
    public function test_only_an_open_or_cancelling_order_can_be_filled(Closure $order): void
    {
        $order = $order();
        $before = $order->state();
        $recorder = new TestDomainEventRecorder;

        try {
            $order->recordFill(ExecutedQuantity::of(95), new DateTimeImmutable(self::FILLED_AT), $recorder);
            $this->fail('Only an open or cancelling order was expected to be filled.');
        } catch (InvalidOrderTransitionException $refusal) {
            $this->assertSame(sprintf('Only an open or cancelling order can be filled, and the order "%s" is %s.', OrderBuilder::ID, $before->status->value), $refusal->getMessage());
        }

        $this->assertEquals($before, $order->state());
        $this->assertSame([], $recorder->events());
    }
}
