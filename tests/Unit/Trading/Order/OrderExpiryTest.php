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
use TradeManeuver\Trading\Domain\Order\Event\OrderExpired;
use TradeManeuver\Trading\Domain\Order\Exception\InvalidOrderTransitionException;
use TradeManeuver\Trading\Domain\Order\Exception\InvalidOrderValueException;
use TradeManeuver\Trading\Domain\Order\Order;
use TradeManeuver\Trading\Domain\Order\ValueObject\ExecutedQuantity;

/**
 * The expiry of an open order: at the end of signal validity it is cancelling, with the cancellation reason "end of
 * signal validity", until the broker confirms the cancellation of its remainder, which makes it expired with the
 * executed quantity. The open order of the builder has the quantity 95.
 */
final class OrderExpiryTest extends TestCase
{
    private const string EXPIRED_AT = '2026-11-10T16:00:05.500000Z';

    /**
     * @return iterable<string, array{int, ExecutionProgress}>
     */
    public static function executedQuantities(): iterable
    {
        yield 'no fill' => [0, ExecutionProgress::None];
        yield 'a partial fill' => [40, ExecutionProgress::Partial];
    }

    #[DataProvider('executedQuantities')]
    public function test_an_open_order_is_cancelling_with_the_reason_end_of_signal_validity_when_its_signal_validity_ends(int $executedQuantity, ExecutionProgress $executionProgress): void
    {
        $order = OrderBuilder::open();
        if ($executedQuantity > 0) {
            $order->recordFill(ExecutedQuantity::of($executedQuantity), new DateTimeImmutable(OrderBuilder::ACCEPTED_AT), new TestDomainEventRecorder);
        }
        $recorder = new TestDomainEventRecorder;

        $changed = $order->endSignalValidity(new DateTimeImmutable(TradeSignalBuilder::VALID_UNTIL), new DateTimeImmutable(OrderBuilder::CANCELLATION_STARTED_AT), $recorder);

        $this->assertTrue($changed);
        $this->assertFalse($order->hasEnded(), 'A cancelling order has not ended until the broker confirms the cancellation.');
        $state = $order->state();
        $this->assertSame(OrderStatus::Cancelling, $state->status);
        $this->assertSame(CancellationReason::EndOfSignalValidity, $state->cancellationReason);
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
        $this->assertSame(CancellationReason::EndOfSignalValidity, $event->reason);
        $this->assertSame(OrderBuilder::CANCELLATION_STARTED_AT, $event->startedAt->format('Y-m-d\TH:i:s.u\Z'));
    }

    public function test_a_cancelling_order_changes_no_more_when_the_end_of_signal_validity_is_applied_again_and_its_cancellation_is_requested_again(): void
    {
        $order = OrderBuilder::cancelling();
        $cancelling = $order->state();
        $recorder = new TestDomainEventRecorder;

        $changed = $order->endSignalValidity(new DateTimeImmutable(TradeSignalBuilder::VALID_UNTIL), new DateTimeImmutable('2026-11-10T16:01:00Z'), $recorder);

        $this->assertFalse($changed);
        $this->assertEquals($cancelling, $order->state());
        $this->assertSame([], $recorder->events());
        $this->assertSame('tm-'.OrderBuilder::ID, $order->cancellationToRequest()?->toString(), 'A cancellation the broker has not confirmed is requested again.');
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
    public function test_the_confirmed_cancellation_of_a_cancelling_order_makes_it_expired_with_the_executed_quantity(int $filledBefore, int $confirmedExecutedQuantity, int $executedQuantity, ExecutionProgress $executionProgress): void
    {
        $order = OrderBuilder::cancelling($filledBefore);
        $recorder = new TestDomainEventRecorder;

        $changed = $order->confirmCancellation(ExecutedQuantity::of($confirmedExecutedQuantity), new DateTimeImmutable(self::EXPIRED_AT), $recorder);

        $this->assertTrue($changed);
        $this->assertTrue($order->hasEnded());
        $state = $order->state();
        $this->assertSame(OrderStatus::Expired, $state->status);
        $this->assertSame(CancellationReason::EndOfSignalValidity, $state->cancellationReason);
        $this->assertSame(self::EXPIRED_AT, $state->endedAt?->format('Y-m-d\TH:i:s.u\Z'));
        $this->assertSame($executionProgress, $state->executionProgress);
        $this->assertSame($executedQuantity, $state->executedQuantity->units());
        $this->assertSame($executedQuantity, $order->executedQuantity()->units());
        $this->assertSame(OrderBuilder::BROKER_ORDER_ID, $state->brokerOrderId?->toString());
        $this->assertNull($order->cancellationToRequest(), 'An expired order needs no further cancellation.');
        $events = $recorder->events();
        $this->assertCount(1, $events);
        $event = $events[0];
        $this->assertInstanceOf(OrderExpired::class, $event);
        $this->assertSame(OrderBuilder::ID, $event->id->toString());
        $this->assertSame(TradeSignalBuilder::ID, $event->tradeSignalId->toString());
        $this->assertSame('tm-'.OrderBuilder::ID, $event->clientOrderId->toString());
        $this->assertSame(OrderBuilder::BROKER_ORDER_ID, $event->brokerOrderId->toString());
        $this->assertSame($executedQuantity, $event->executedQuantity->units());
        $this->assertSame(self::EXPIRED_AT, $event->expiredAt->format('Y-m-d\TH:i:s.u\Z'));
    }

    public function test_a_cancellation_confirmed_again_changes_nothing_and_records_nothing(): void
    {
        $order = OrderBuilder::cancelling(40);
        $order->confirmCancellation(ExecutedQuantity::of(40), new DateTimeImmutable(self::EXPIRED_AT), new TestDomainEventRecorder);
        $expired = $order->state();
        $recorder = new TestDomainEventRecorder;

        $changed = $order->confirmCancellation(ExecutedQuantity::of(40), new DateTimeImmutable('2026-11-10T16:01:00Z'), $recorder);

        $this->assertFalse($changed);
        $this->assertEquals($expired, $order->state());
        $this->assertSame([], $recorder->events());
    }

    public function test_the_end_of_signal_validity_leaves_an_expired_order_as_it_is(): void
    {
        $order = OrderBuilder::cancelling();
        $order->confirmCancellation(ExecutedQuantity::none(), new DateTimeImmutable(self::EXPIRED_AT), new TestDomainEventRecorder);
        $expired = $order->state();
        $recorder = new TestDomainEventRecorder;

        $changed = $order->endSignalValidity(new DateTimeImmutable(TradeSignalBuilder::VALID_UNTIL), new DateTimeImmutable('2026-11-10T16:01:00Z'), $recorder);

        $this->assertFalse($changed);
        $this->assertEquals($expired, $order->state());
        $this->assertSame([], $recorder->events());
    }

    public function test_the_confirmed_executed_quantity_never_exceeds_the_order_quantity(): void
    {
        $order = OrderBuilder::cancelling();
        $before = $order->state();
        $recorder = new TestDomainEventRecorder;

        try {
            $order->confirmCancellation(ExecutedQuantity::of(96), new DateTimeImmutable(self::EXPIRED_AT), $recorder);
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
    public static function ordersThatAreNotCancelling(): iterable
    {
        yield 'awaiting approval' => [static fn (): Order => OrderBuilder::awaitingApproval()];
        yield 'submitting' => [static fn (): Order => OrderBuilder::submitting()];
        yield 'open' => [static fn (): Order => OrderBuilder::open()];
    }

    /**
     * @param  Closure(): Order  $order
     */
    #[DataProvider('ordersThatAreNotCancelling')]
    public function test_only_a_cancelling_order_has_its_cancellation_confirmed(Closure $order): void
    {
        $order = $order();
        $before = $order->state();
        $recorder = new TestDomainEventRecorder;

        try {
            $order->confirmCancellation(ExecutedQuantity::none(), new DateTimeImmutable(self::EXPIRED_AT), $recorder);
            $this->fail('Only a cancelling order was expected to have its cancellation confirmed.');
        } catch (InvalidOrderTransitionException $refusal) {
            $this->assertSame(sprintf('Only a cancelling order can have its cancellation confirmed, and the order "%s" is %s.', OrderBuilder::ID, $before->status->value), $refusal->getMessage());
        }

        $this->assertEquals($before, $order->state());
        $this->assertSame([], $recorder->events());
    }
}
