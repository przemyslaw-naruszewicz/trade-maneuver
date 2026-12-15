<?php

declare(strict_types=1);

namespace Tests\Unit\Trading\Order;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Trading\Order\Support\OrderBuilder;
use Tests\Unit\Trading\Support\TestDomainEventRecorder;
use Tests\Unit\Trading\TradeSignal\Support\TradeSignalBuilder;
use TradeManeuver\Trading\Domain\Order\Enum\CancellationReason;
use TradeManeuver\Trading\Domain\Order\Enum\ExecutionProgress;
use TradeManeuver\Trading\Domain\Order\Enum\OrderStatus;
use TradeManeuver\Trading\Domain\Order\Event\OrderFilled;
use TradeManeuver\Trading\Domain\Order\Event\OrderPartlyFilled;
use TradeManeuver\Trading\Domain\Order\Exception\InvalidOrderTransitionException;
use TradeManeuver\Trading\Domain\Order\Order;
use TradeManeuver\Trading\Domain\Order\ValueObject\ExecutedQuantity;

/**
 * Fills that the broker reports for a cancelling order still update its execution progress, and an order whose entire
 * quantity the broker reports executed while cancelling ends as filled. The open order of the builder has the
 * quantity 95.
 */
final class OrderFilledWhileCancellingTest extends TestCase
{
    private const string FILLED_AT = '2026-11-10T16:00:03.500000Z';

    public function test_a_partial_fill_reported_while_cancelling_updates_the_execution_progress_and_the_order_stays_cancelling(): void
    {
        $order = OrderBuilder::cancelling(40);
        $recorder = new TestDomainEventRecorder;

        $changed = $order->recordFill(ExecutedQuantity::of(60), new DateTimeImmutable(self::FILLED_AT), $recorder);

        $this->assertTrue($changed);
        $state = $order->state();
        $this->assertSame(OrderStatus::Cancelling, $state->status);
        $this->assertSame(ExecutionProgress::Partial, $state->executionProgress);
        $this->assertSame(60, $state->executedQuantity->units());
        $this->assertNull($state->endedAt);
        $this->assertSame('tm-'.OrderBuilder::ID, $order->cancellationToRequest()?->toString());
        $events = $recorder->events();
        $this->assertCount(1, $events);
        $this->assertInstanceOf(OrderPartlyFilled::class, $events[0]);
        $this->assertSame(60, $events[0]->executedQuantity->units());
    }

    public function test_a_fill_of_the_remainder_reported_while_cancelling_ends_the_order_as_filled(): void
    {
        $order = OrderBuilder::cancelling(40);
        $recorder = new TestDomainEventRecorder;

        $changed = $order->recordFill(ExecutedQuantity::of(95), new DateTimeImmutable(self::FILLED_AT), $recorder);

        $this->assertTrue($changed);
        $this->assertFilledWhileCancelling($order, $recorder);
    }

    public function test_a_cancellation_confirmed_with_the_entire_quantity_executed_ends_the_order_as_filled(): void
    {
        $order = OrderBuilder::cancelling(40);
        $recorder = new TestDomainEventRecorder;

        $changed = $order->confirmCancellation(ExecutedQuantity::of(95), new DateTimeImmutable(self::FILLED_AT), $recorder);

        $this->assertTrue($changed);
        $this->assertFilledWhileCancelling($order, $recorder);
    }

    public function test_a_cancellation_confirmed_after_the_order_filled_while_cancelling_changes_nothing(): void
    {
        $order = OrderBuilder::cancelling(40);
        $order->recordFill(ExecutedQuantity::of(95), new DateTimeImmutable(self::FILLED_AT), new TestDomainEventRecorder);
        $filled = $order->state();
        $recorder = new TestDomainEventRecorder;

        $changed = $order->confirmCancellation(ExecutedQuantity::of(95), new DateTimeImmutable('2026-11-10T16:00:10Z'), $recorder);

        $this->assertFalse($changed);
        $this->assertEquals($filled, $order->state());
        $this->assertSame([], $recorder->events());
    }

    public function test_a_fill_above_the_executed_quantity_of_an_expired_order_is_refused(): void
    {
        $order = OrderBuilder::cancelling(40);
        $order->confirmCancellation(ExecutedQuantity::of(40), new DateTimeImmutable(self::FILLED_AT), new TestDomainEventRecorder);
        $expired = $order->state();
        $recorder = new TestDomainEventRecorder;

        try {
            $order->recordFill(ExecutedQuantity::of(41), new DateTimeImmutable('2026-11-10T16:00:10Z'), $recorder);
            $this->fail('A fill of an expired order was expected to be refused.');
        } catch (InvalidOrderTransitionException $refusal) {
            $this->assertSame(sprintf('Only an open or cancelling order can be filled, and the order "%s" is expired.', OrderBuilder::ID), $refusal->getMessage());
        }

        $this->assertEquals($expired, $order->state());
        $this->assertSame([], $recorder->events());
    }

    public function test_a_fill_already_confirmed_with_the_cancellation_changes_nothing(): void
    {
        $order = OrderBuilder::cancelling();
        $order->confirmCancellation(ExecutedQuantity::of(40), new DateTimeImmutable(self::FILLED_AT), new TestDomainEventRecorder);
        $expired = $order->state();
        $recorder = new TestDomainEventRecorder;

        $changed = $order->recordFill(ExecutedQuantity::of(40), new DateTimeImmutable('2026-11-10T16:00:10Z'), $recorder);

        $this->assertFalse($changed);
        $this->assertEquals($expired, $order->state());
        $this->assertSame([], $recorder->events());
    }

    private function assertFilledWhileCancelling(Order $order, TestDomainEventRecorder $recorder): void
    {
        $this->assertTrue($order->hasEnded());
        $state = $order->state();
        $this->assertSame(OrderStatus::Filled, $state->status);
        $this->assertSame(ExecutionProgress::Complete, $state->executionProgress);
        $this->assertSame(95, $state->executedQuantity->units());
        $this->assertSame(self::FILLED_AT, $state->endedAt?->format('Y-m-d\TH:i:s.u\Z'));
        $this->assertSame(CancellationReason::EndOfSignalValidity, $state->cancellationReason, 'The order keeps the reason it was cancelling for.');
        $this->assertNull($order->cancellationToRequest(), 'A filled order needs no further cancellation.');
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
}
