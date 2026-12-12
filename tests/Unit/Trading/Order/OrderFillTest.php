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
use TradeManeuver\Trading\Domain\Order\Exception\InvalidOrderTransitionException;
use TradeManeuver\Trading\Domain\Order\Exception\InvalidOrderValueException;
use TradeManeuver\Trading\Domain\Order\Exception\PartialFillNotSupportedException;
use TradeManeuver\Trading\Domain\Order\Order;
use TradeManeuver\Trading\Domain\Order\ValueObject\ExecutedQuantity;

/**
 * The executed quantity that the broker reports for an open order: a fill of the entire quantity completes the
 * execution progress and ends the order as filled, and a report already recorded changes nothing.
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

    public function test_a_fill_of_part_of_the_quantity_is_refused(): void
    {
        $order = OrderBuilder::open();
        $before = $order->state();
        $recorder = new TestDomainEventRecorder;

        try {
            $order->recordFill(ExecutedQuantity::of(94), new DateTimeImmutable(self::FILLED_AT), $recorder);
            $this->fail('A fill of part of the quantity was expected to be refused.');
        } catch (PartialFillNotSupportedException $refusal) {
            $this->assertSame(sprintf('The broker reported 94 of the 95 units of the order "%s" as executed, and only a complete fill is processed.', OrderBuilder::ID), $refusal->getMessage());
        }

        $this->assertEquals($before, $order->state());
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
    }

    /**
     * @param  Closure(): Order  $order
     */
    #[DataProvider('ordersThatAreNotOpen')]
    public function test_only_an_open_order_can_be_filled(Closure $order): void
    {
        $order = $order();
        $before = $order->state();
        $recorder = new TestDomainEventRecorder;

        try {
            $order->recordFill(ExecutedQuantity::of(95), new DateTimeImmutable(self::FILLED_AT), $recorder);
            $this->fail('Only an open order was expected to be filled.');
        } catch (InvalidOrderTransitionException $refusal) {
            $this->assertSame(sprintf('Only an open order can be filled, and the order "%s" is %s.', OrderBuilder::ID, $before->status->value), $refusal->getMessage());
        }

        $this->assertEquals($before, $order->state());
        $this->assertSame([], $recorder->events());
    }
}
