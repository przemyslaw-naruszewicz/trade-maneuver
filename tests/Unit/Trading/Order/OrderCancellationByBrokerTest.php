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
use TradeManeuver\Trading\Domain\Order\Event\OrderCancelled;
use TradeManeuver\Trading\Domain\Order\Event\OrderExpired;
use TradeManeuver\Trading\Domain\Order\Event\OrderFilled;
use TradeManeuver\Trading\Domain\Order\Exception\InvalidOrderTransitionException;
use TradeManeuver\Trading\Domain\Order\Exception\InvalidOrderValueException;
use TradeManeuver\Trading\Domain\Order\Order;
use TradeManeuver\Trading\Domain\Order\ValueObject\ExecutedQuantity;

/**
 * A cancellation that the broker made on its own, outside Trade Maneuver. An open order ends as cancelled with the
 * executed quantity. A cancelling order ends as its cancellation reason decides, as when the broker confirms the
 * cancellation Trade Maneuver requested. The open order of the builder has the quantity 95.
 */
final class OrderCancellationByBrokerTest extends TestCase
{
    private const string CANCELLED_AT = '2026-11-09T14:30:00.750000Z';

    /**
     * @return iterable<string, array{int, int, int, ExecutionProgress}>
     */
    public static function cancellationsOfAnOpenOrder(): iterable
    {
        yield 'no fill' => [0, 0, 0, ExecutionProgress::None];
        yield 'a partial fill reported before' => [40, 40, 40, ExecutionProgress::Partial];
        yield 'a partial fill reported only with the cancellation' => [0, 40, 40, ExecutionProgress::Partial];
        yield 'a fill reported before above the one reported with the cancellation' => [60, 40, 60, ExecutionProgress::Partial];
    }

    #[DataProvider('cancellationsOfAnOpenOrder')]
    public function test_an_open_order_the_broker_cancels_on_its_own_ends_as_cancelled_with_the_executed_quantity(int $filledBefore, int $reportedExecutedQuantity, int $executedQuantity, ExecutionProgress $executionProgress): void
    {
        $order = OrderBuilder::open();
        if ($filledBefore > 0) {
            $order->recordFill(ExecutedQuantity::of($filledBefore), new DateTimeImmutable(OrderBuilder::ACCEPTED_AT), new TestDomainEventRecorder);
        }
        $recorder = new TestDomainEventRecorder;

        $changed = $order->recordCancellationByBroker(ExecutedQuantity::of($reportedExecutedQuantity), new DateTimeImmutable(self::CANCELLED_AT), $recorder);

        $this->assertTrue($changed);
        $this->assertTrue($order->hasEnded());
        $state = $order->state();
        $this->assertSame(OrderStatus::Cancelled, $state->status);
        $this->assertNull($state->cancellationReason, 'Trade Maneuver never asked the broker to cancel the order.');
        $this->assertSame(self::CANCELLED_AT, $state->endedAt?->format('Y-m-d\TH:i:s.u\Z'));
        $this->assertSame($executionProgress, $state->executionProgress);
        $this->assertSame($executedQuantity, $state->executedQuantity->units());
        $this->assertSame($executedQuantity, $order->executedQuantity()->units());
        $this->assertSame(OrderBuilder::BROKER_ORDER_ID, $state->brokerOrderId?->toString());
        $this->assertNull($order->cancellationToRequest());
        $events = $recorder->events();
        $this->assertCount(1, $events);
        $event = $events[0];
        $this->assertInstanceOf(OrderCancelled::class, $event);
        $this->assertSame(OrderBuilder::ID, $event->id->toString());
        $this->assertSame(TradeSignalBuilder::ID, $event->tradeSignalId->toString());
        $this->assertSame('tm-'.OrderBuilder::ID, $event->clientOrderId?->toString());
        $this->assertSame(OrderBuilder::BROKER_ORDER_ID, $event->brokerOrderId?->toString());
        $this->assertSame($executedQuantity, $event->executedQuantity->units());
        $this->assertNull($event->reason);
        $this->assertSame(self::CANCELLED_AT, $event->cancelledAt->format('Y-m-d\TH:i:s.u\Z'));
    }

    public function test_an_open_order_the_broker_reports_cancelled_with_its_entire_quantity_executed_ends_as_filled(): void
    {
        $order = OrderBuilder::open();
        $recorder = new TestDomainEventRecorder;

        $changed = $order->recordCancellationByBroker(ExecutedQuantity::of(95), new DateTimeImmutable(self::CANCELLED_AT), $recorder);

        $this->assertTrue($changed);
        $state = $order->state();
        $this->assertSame(OrderStatus::Filled, $state->status);
        $this->assertSame(ExecutionProgress::Complete, $state->executionProgress);
        $this->assertSame(95, $state->executedQuantity->units());
        $events = $recorder->events();
        $this->assertCount(1, $events);
        $this->assertInstanceOf(OrderFilled::class, $events[0]);
    }

    public function test_an_order_the_operator_cancelled_ends_as_cancelled_when_the_broker_cancels_it_on_its_own_first(): void
    {
        $order = OrderBuilder::cancellingByOperator(40);
        $recorder = new TestDomainEventRecorder;

        $changed = $order->recordCancellationByBroker(ExecutedQuantity::of(40), new DateTimeImmutable(self::CANCELLED_AT), $recorder);

        $this->assertTrue($changed);
        $state = $order->state();
        $this->assertSame(OrderStatus::Cancelled, $state->status);
        $this->assertSame(CancellationReason::Operator, $state->cancellationReason);
        $this->assertSame(40, $state->executedQuantity->units());
        $events = $recorder->events();
        $this->assertCount(1, $events);
        $this->assertInstanceOf(OrderCancelled::class, $events[0]);
        $this->assertSame(CancellationReason::Operator, $events[0]->reason);
    }

    public function test_an_order_cancelling_at_the_end_of_signal_validity_ends_as_expired_when_the_broker_cancels_it_on_its_own_first(): void
    {
        $order = OrderBuilder::cancelling(40);
        $recorder = new TestDomainEventRecorder;

        $changed = $order->recordCancellationByBroker(ExecutedQuantity::of(40), new DateTimeImmutable('2026-11-10T16:00:05Z'), $recorder);

        $this->assertTrue($changed);
        $this->assertSame(OrderStatus::Expired, $order->state()->status);
        $events = $recorder->events();
        $this->assertCount(1, $events);
        $this->assertInstanceOf(OrderExpired::class, $events[0]);
        $this->assertSame(40, $events[0]->executedQuantity->units());
    }

    public function test_a_cancellation_by_the_broker_reported_again_changes_nothing_and_records_nothing(): void
    {
        $order = OrderBuilder::open();
        $order->recordCancellationByBroker(ExecutedQuantity::of(5), new DateTimeImmutable(self::CANCELLED_AT), new TestDomainEventRecorder);
        $cancelled = $order->state();
        $recorder = new TestDomainEventRecorder;

        $changed = $order->recordCancellationByBroker(ExecutedQuantity::of(5), new DateTimeImmutable('2026-11-09T14:31:00Z'), $recorder);

        $this->assertFalse($changed);
        $this->assertEquals($cancelled, $order->state());
        $this->assertSame([], $recorder->events());
    }

    public function test_a_cancellation_by_the_broker_reported_after_the_order_filled_changes_nothing(): void
    {
        $order = OrderBuilder::open();
        $order->recordFill(ExecutedQuantity::of(95), new DateTimeImmutable(OrderBuilder::ACCEPTED_AT), new TestDomainEventRecorder);
        $filled = $order->state();
        $recorder = new TestDomainEventRecorder;

        $changed = $order->recordCancellationByBroker(ExecutedQuantity::of(95), new DateTimeImmutable(self::CANCELLED_AT), $recorder);

        $this->assertFalse($changed);
        $this->assertEquals($filled, $order->state());
        $this->assertSame([], $recorder->events());
    }

    public function test_the_executed_quantity_reported_with_a_cancellation_by_the_broker_never_exceeds_the_order_quantity(): void
    {
        $order = OrderBuilder::open();
        $before = $order->state();
        $recorder = new TestDomainEventRecorder;

        try {
            $order->recordCancellationByBroker(ExecutedQuantity::of(96), new DateTimeImmutable(self::CANCELLED_AT), $recorder);
            $this->fail('An executed quantity above the order quantity was expected to be refused.');
        } catch (InvalidOrderValueException $refusal) {
            $this->assertSame(sprintf('The executed quantity 96 exceeds the quantity 95 of the order "%s".', OrderBuilder::ID), $refusal->getMessage());
        }

        $this->assertEquals($before, $order->state());
        $this->assertSame([], $recorder->events());
    }

    /**
     * @return iterable<string, array{Closure(): Order}>
     */
    public static function ordersTheBrokerDoesNotHoldOpen(): iterable
    {
        yield 'awaiting approval' => [static fn (): Order => OrderBuilder::awaitingApproval()];
        yield 'approved' => [static fn (): Order => OrderBuilder::approved()];
        yield 'submitting' => [static fn (): Order => OrderBuilder::submitting()];
        yield 'rejected' => [static fn (): Order => OrderBuilder::rejected()];
    }

    /**
     * @param  Closure(): Order  $order
     */
    #[DataProvider('ordersTheBrokerDoesNotHoldOpen')]
    public function test_only_an_open_or_cancelling_order_can_be_cancelled_by_the_broker(Closure $order): void
    {
        $order = $order();
        $before = $order->state();
        $recorder = new TestDomainEventRecorder;

        try {
            $order->recordCancellationByBroker(ExecutedQuantity::none(), new DateTimeImmutable(self::CANCELLED_AT), $recorder);
            $this->fail('Only an open or cancelling order was expected to be cancelled by the broker.');
        } catch (InvalidOrderTransitionException $refusal) {
            $this->assertSame(sprintf('Only an open or cancelling order can be cancelled by the broker, and the order "%s" is %s.', OrderBuilder::ID, $before->status->value), $refusal->getMessage());
        }

        $this->assertEquals($before, $order->state());
        $this->assertSame([], $recorder->events());
    }
}
