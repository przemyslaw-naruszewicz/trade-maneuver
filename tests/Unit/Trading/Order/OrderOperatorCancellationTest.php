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
use TradeManeuver\Trading\Domain\Order\Enum\CancellationReason;
use TradeManeuver\Trading\Domain\Order\Enum\ExecutionProgress;
use TradeManeuver\Trading\Domain\Order\Enum\OrderStatus;
use TradeManeuver\Trading\Domain\Order\Event\OrderCancellationStarted;
use TradeManeuver\Trading\Domain\Order\Event\OrderCancelled;
use TradeManeuver\Trading\Domain\Order\Event\OrderFilled;
use TradeManeuver\Trading\Domain\Order\Exception\SignalValidityEndedException;
use TradeManeuver\Trading\Domain\Order\Order;
use TradeManeuver\Trading\Domain\Order\ValueObject\ExecutedQuantity;

/**
 * The operator's cancellation of an order. An approved order never reached the broker, so it ends as cancelled at
 * once. An open order is cancelling, with the cancellation reason "operator", until the broker confirms the
 * cancellation of its remainder, which makes it cancelled with the executed quantity. The approved and open orders of
 * the builder have the quantity 95.
 */
final class OrderOperatorCancellationTest extends TestCase
{
    private const string CANCELLED_AT = '2026-11-09T12:00:00.250000Z';

    private const string CONFIRMED_AT = '2026-11-09T12:00:05.500000Z';

    public function test_an_approved_order_cancelled_by_the_operator_ends_as_cancelled_with_the_executed_quantity_zero(): void
    {
        $order = OrderBuilder::approved();
        $before = $order->state();
        $recorder = new TestDomainEventRecorder;

        $order->cancel(self::validUntil(), new DateTimeImmutable(self::CANCELLED_AT), $recorder);

        $this->assertTrue($order->hasEnded());
        $state = $order->state();
        $this->assertSame(OrderStatus::Cancelled, $state->status);
        $this->assertSame(self::CANCELLED_AT, $state->endedAt?->format('Y-m-d\TH:i:s.u\Z'));
        $this->assertSame(ExecutionProgress::None, $state->executionProgress);
        $this->assertSame(0, $state->executedQuantity->units());
        $this->assertSame(0, $order->executedQuantity()->units());
        $this->assertNull($state->brokerOrderId);
        $this->assertNull($state->submissionStartedAt);
        $this->assertNull($state->cancellationReason, 'An order cancelled before its submission was never cancelling at the broker.');
        $this->assertEquals($before->limitPrice, $state->limitPrice);
        $this->assertEquals($before->quantity, $state->quantity);
        $this->assertNull($order->cancellationToRequest(), 'An order that never reached the broker is not cancelled there.');
        $events = $recorder->events();
        $this->assertCount(1, $events);
        $event = $events[0];
        $this->assertInstanceOf(OrderCancelled::class, $event);
        $this->assertSame(OrderBuilder::ID, $event->id->toString());
        $this->assertSame(TradeSignalBuilder::ID, $event->tradeSignalId->toString());
        $this->assertNull($event->clientOrderId);
        $this->assertNull($event->brokerOrderId);
        $this->assertSame(0, $event->executedQuantity->units());
        $this->assertSame(CancellationReason::Operator, $event->reason);
        $this->assertSame(self::CANCELLED_AT, $event->cancelledAt->format('Y-m-d\TH:i:s.u\Z'));
    }

    /**
     * @return iterable<string, array{int, ExecutionProgress}>
     */
    public static function executedQuantities(): iterable
    {
        yield 'no fill' => [0, ExecutionProgress::None];
        yield 'a partial fill' => [40, ExecutionProgress::Partial];
    }

    #[DataProvider('executedQuantities')]
    public function test_an_open_order_cancelled_by_the_operator_is_cancelling_with_the_reason_operator(int $executedQuantity, ExecutionProgress $executionProgress): void
    {
        $order = OrderBuilder::open();
        if ($executedQuantity > 0) {
            $order->recordFill(ExecutedQuantity::of($executedQuantity), new DateTimeImmutable(OrderBuilder::ACCEPTED_AT), new TestDomainEventRecorder);
        }
        $recorder = new TestDomainEventRecorder;

        $order->cancel(self::validUntil(), new DateTimeImmutable(self::CANCELLED_AT), $recorder);

        $this->assertFalse($order->hasEnded(), 'A cancelling order has not ended until the broker confirms the cancellation.');
        $state = $order->state();
        $this->assertSame(OrderStatus::Cancelling, $state->status);
        $this->assertSame(CancellationReason::Operator, $state->cancellationReason);
        $this->assertNull($state->endedAt);
        $this->assertSame($executionProgress, $state->executionProgress);
        $this->assertSame($executedQuantity, $state->executedQuantity->units());
        $this->assertSame(OrderBuilder::BROKER_ORDER_ID, $state->brokerOrderId?->toString());
        $this->assertSame('tm-'.OrderBuilder::ID, $order->cancellationToRequest()?->toString());
        $events = $recorder->events();
        $this->assertCount(1, $events);
        $event = $events[0];
        $this->assertInstanceOf(OrderCancellationStarted::class, $event);
        $this->assertSame(OrderBuilder::ID, $event->id->toString());
        $this->assertSame(TradeSignalBuilder::ID, $event->tradeSignalId->toString());
        $this->assertSame('tm-'.OrderBuilder::ID, $event->clientOrderId->toString());
        $this->assertSame(OrderBuilder::BROKER_ORDER_ID, $event->brokerOrderId->toString());
        $this->assertSame(CancellationReason::Operator, $event->reason);
        $this->assertSame(self::CANCELLED_AT, $event->startedAt->format('Y-m-d\TH:i:s.u\Z'));
    }

    /**
     * @return iterable<string, array{int, int, int, ExecutionProgress}>
     */
    public static function confirmedCancellations(): iterable
    {
        yield 'no fill' => [0, 0, 0, ExecutionProgress::None];
        yield 'a partial fill reported before' => [40, 40, 40, ExecutionProgress::Partial];
        yield 'a partial fill reported only with the cancellation' => [0, 40, 40, ExecutionProgress::Partial];
        yield 'a fill reported before above the one confirmed' => [60, 40, 60, ExecutionProgress::Partial];
    }

    #[DataProvider('confirmedCancellations')]
    public function test_the_confirmed_cancellation_of_an_order_the_operator_cancelled_makes_it_cancelled_with_the_executed_quantity(int $filledBefore, int $confirmedExecutedQuantity, int $executedQuantity, ExecutionProgress $executionProgress): void
    {
        $order = OrderBuilder::cancellingByOperator($filledBefore);
        $recorder = new TestDomainEventRecorder;

        $changed = $order->confirmCancellation(ExecutedQuantity::of($confirmedExecutedQuantity), new DateTimeImmutable(self::CONFIRMED_AT), $recorder);

        $this->assertTrue($changed);
        $this->assertTrue($order->hasEnded());
        $state = $order->state();
        $this->assertSame(OrderStatus::Cancelled, $state->status);
        $this->assertSame(CancellationReason::Operator, $state->cancellationReason);
        $this->assertSame(self::CONFIRMED_AT, $state->endedAt?->format('Y-m-d\TH:i:s.u\Z'));
        $this->assertSame($executionProgress, $state->executionProgress);
        $this->assertSame($executedQuantity, $state->executedQuantity->units());
        $this->assertSame($executedQuantity, $order->executedQuantity()->units());
        $this->assertSame(OrderBuilder::BROKER_ORDER_ID, $state->brokerOrderId?->toString());
        $this->assertNull($order->cancellationToRequest(), 'A cancelled order needs no further cancellation.');
        $events = $recorder->events();
        $this->assertCount(1, $events);
        $event = $events[0];
        $this->assertInstanceOf(OrderCancelled::class, $event);
        $this->assertSame(OrderBuilder::ID, $event->id->toString());
        $this->assertSame(TradeSignalBuilder::ID, $event->tradeSignalId->toString());
        $this->assertSame('tm-'.OrderBuilder::ID, $event->clientOrderId?->toString());
        $this->assertSame(OrderBuilder::BROKER_ORDER_ID, $event->brokerOrderId?->toString());
        $this->assertSame($executedQuantity, $event->executedQuantity->units());
        $this->assertSame(CancellationReason::Operator, $event->reason);
        $this->assertSame(self::CONFIRMED_AT, $event->cancelledAt->format('Y-m-d\TH:i:s.u\Z'));
    }

    public function test_a_cancellation_the_operator_requested_confirmed_with_the_entire_quantity_executed_ends_the_order_as_filled(): void
    {
        $order = OrderBuilder::cancellingByOperator(40);
        $recorder = new TestDomainEventRecorder;

        $changed = $order->confirmCancellation(ExecutedQuantity::of(95), new DateTimeImmutable(self::CONFIRMED_AT), $recorder);

        $this->assertTrue($changed);
        $state = $order->state();
        $this->assertSame(OrderStatus::Filled, $state->status);
        $this->assertSame(CancellationReason::Operator, $state->cancellationReason);
        $this->assertSame(ExecutionProgress::Complete, $state->executionProgress);
        $this->assertSame(95, $state->executedQuantity->units());
        $events = $recorder->events();
        $this->assertCount(1, $events);
        $this->assertInstanceOf(OrderFilled::class, $events[0]);
        $this->assertSame(95, $events[0]->executedQuantity->units());
    }

    public function test_the_end_of_signal_validity_leaves_an_order_the_operator_cancelled_cancelling_for_the_reason_operator(): void
    {
        $order = OrderBuilder::cancellingByOperator(40);
        $cancelling = $order->state();
        $recorder = new TestDomainEventRecorder;

        $changed = $order->endSignalValidity(self::validUntil(), new DateTimeImmutable(OrderBuilder::CANCELLATION_STARTED_AT), $recorder);

        $this->assertFalse($changed);
        $this->assertEquals($cancelling, $order->state());
        $this->assertSame(CancellationReason::Operator, $order->state()->cancellationReason);
        $this->assertSame([], $recorder->events());
        $this->assertSame('tm-'.OrderBuilder::ID, $order->cancellationToRequest()?->toString(), 'A cancellation the broker has not confirmed is requested again.');
    }

    public function test_an_order_the_operator_cancelled_ends_as_cancelled_when_the_broker_confirms_after_its_signal_validity_ended(): void
    {
        $order = OrderBuilder::cancellingByOperator(40);
        $order->endSignalValidity(self::validUntil(), new DateTimeImmutable(OrderBuilder::CANCELLATION_STARTED_AT), new TestDomainEventRecorder);
        $recorder = new TestDomainEventRecorder;

        $order->confirmCancellation(ExecutedQuantity::of(40), new DateTimeImmutable('2026-11-10T16:00:05Z'), $recorder);

        $this->assertSame(OrderStatus::Cancelled, $order->state()->status);
        $events = $recorder->events();
        $this->assertCount(1, $events);
        $this->assertInstanceOf(OrderCancelled::class, $events[0]);
        $this->assertSame(40, $events[0]->executedQuantity->units());
    }

    public function test_a_cancellation_confirmed_again_after_the_order_the_operator_cancelled_ended_changes_nothing(): void
    {
        $order = OrderBuilder::cancellingByOperator(40);
        $order->confirmCancellation(ExecutedQuantity::of(40), new DateTimeImmutable(self::CONFIRMED_AT), new TestDomainEventRecorder);
        $cancelled = $order->state();
        $recorder = new TestDomainEventRecorder;

        $changed = $order->confirmCancellation(ExecutedQuantity::of(40), new DateTimeImmutable('2026-11-09T12:01:00Z'), $recorder);

        $this->assertFalse($changed);
        $this->assertEquals($cancelled, $order->state());
        $this->assertSame([], $recorder->events());
    }

    /**
     * @return iterable<string, array{Closure(): Order}>
     */
    public static function ordersTheOperatorMayCancel(): iterable
    {
        yield 'approved' => [static fn (): Order => OrderBuilder::approved()];
        yield 'open' => [static fn (): Order => OrderBuilder::open()];
    }

    /**
     * @param  Closure(): Order  $order
     */
    #[DataProvider('ordersTheOperatorMayCancel')]
    public function test_the_operator_can_no_longer_cancel_an_order_once_its_signal_validity_has_ended(Closure $order): void
    {
        $order = $order();
        $before = $order->state();
        $recorder = new TestDomainEventRecorder;

        try {
            $order->cancel(self::validUntil(), self::validUntil(), $recorder);
            $this->fail('A cancellation at the end of signal validity was expected to be refused.');
        } catch (SignalValidityEndedException $refusal) {
            $this->assertSame(sprintf('The signal validity of the order "%s" ended at 2026-11-10T16:00:00+00:00, so it can no longer be cancelled.', OrderBuilder::ID), $refusal->getMessage());
        }

        $this->assertEquals($before, $order->state());
        $this->assertSame([], $recorder->events());
    }

    private static function validUntil(): DateTimeImmutable
    {
        return new DateTimeImmutable(TradeSignalBuilder::VALID_UNTIL);
    }
}
