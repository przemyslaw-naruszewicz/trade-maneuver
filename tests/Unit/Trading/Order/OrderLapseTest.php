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
use TradeManeuver\Trading\Domain\Order\Event\OrderLapsed;
use TradeManeuver\Trading\Domain\Order\Exception\SignalValidityNotEndedException;
use TradeManeuver\Trading\Domain\Order\Order;

/**
 * The end of signal validity for an order not yet submitted: an order awaiting approval or approved lapses, a terminal
 * status, and records `OrderLapsed`.
 */
final class OrderLapseTest extends TestCase
{
    private const string LAPSED_AT = '2026-11-10T16:00:00.250000Z';

    /**
     * @return iterable<string, array{Closure(): Order, OrderStatus}>
     */
    public static function ordersNotYetSubmitted(): iterable
    {
        yield 'awaiting approval' => [static fn (): Order => OrderBuilder::awaitingApproval(), OrderStatus::AwaitingApproval];
        yield 'approved' => [static fn (): Order => OrderBuilder::approved(), OrderStatus::Approved];
    }

    /**
     * @param  Closure(): Order  $order
     */
    #[DataProvider('ordersNotYetSubmitted')]
    public function test_an_order_not_yet_submitted_lapses_when_its_signal_validity_ends(Closure $order, OrderStatus $previousStatus): void
    {
        $order = $order();
        $before = $order->state();
        $recorder = new TestDomainEventRecorder;

        $changed = $order->endSignalValidity(self::validUntil(), new DateTimeImmutable(self::LAPSED_AT), $recorder);

        $this->assertTrue($changed);
        $this->assertTrue($order->hasEnded());
        $state = $order->state();
        $this->assertSame(OrderStatus::Lapsed, $state->status);
        $this->assertSame(self::LAPSED_AT, $state->endedAt?->format('Y-m-d\TH:i:s.u\Z'));
        $this->assertSame(ExecutionProgress::None, $state->executionProgress);
        $this->assertSame(0, $state->executedQuantity->units());
        $this->assertNull($state->brokerOrderId);
        $this->assertNull($state->cancellationReason);
        $this->assertEquals($before->limitPrice, $state->limitPrice);
        $this->assertEquals($before->quantity, $state->quantity);
        $this->assertNull($order->cancellationToRequest(), 'A lapsed order is never cancelled at the broker.');
        $events = $recorder->events();
        $this->assertCount(1, $events);
        $event = $events[0];
        $this->assertInstanceOf(OrderLapsed::class, $event);
        $this->assertSame(OrderBuilder::ID, $event->id->toString());
        $this->assertSame(TradeSignalBuilder::ID, $event->tradeSignalId->toString());
        $this->assertSame($previousStatus, $event->previousStatus);
        $this->assertSame(self::LAPSED_AT, $event->lapsedAt->format('Y-m-d\TH:i:s.u\Z'));
    }

    public function test_an_order_lapses_at_the_moment_its_signal_validity_ends(): void
    {
        $order = OrderBuilder::awaitingApproval();

        $changed = $order->endSignalValidity(self::validUntil(), self::validUntil(), new TestDomainEventRecorder);

        $this->assertTrue($changed);
        $this->assertSame(OrderStatus::Lapsed, $order->state()->status);
    }

    public function test_an_order_does_not_lapse_before_its_signal_validity_ends(): void
    {
        $order = OrderBuilder::approved();
        $before = $order->state();
        $recorder = new TestDomainEventRecorder;

        try {
            $order->endSignalValidity(self::validUntil(), new DateTimeImmutable('2026-11-10T15:59:59.999999Z'), $recorder);
            $this->fail('The end of signal validity was expected to be refused before the signal validity ends.');
        } catch (SignalValidityNotEndedException $refusal) {
            $this->assertSame(sprintf('The signal validity of the order "%s" ends at 2026-11-10T16:00:00+00:00, so it has not ended at 2026-11-10T15:59:59+00:00.', OrderBuilder::ID), $refusal->getMessage());
        }

        $this->assertEquals($before, $order->state());
        $this->assertSame([], $recorder->events());
    }

    public function test_a_lapsed_order_changes_no_more_when_the_end_of_signal_validity_is_applied_again(): void
    {
        $order = OrderBuilder::awaitingApproval();
        $order->endSignalValidity(self::validUntil(), new DateTimeImmutable(self::LAPSED_AT), new TestDomainEventRecorder);
        $lapsed = $order->state();
        $recorder = new TestDomainEventRecorder;

        $changed = $order->endSignalValidity(self::validUntil(), new DateTimeImmutable('2026-11-10T16:01:00Z'), $recorder);

        $this->assertFalse($changed);
        $this->assertEquals($lapsed, $order->state());
        $this->assertSame([], $recorder->events());
    }

    /**
     * @return iterable<string, array{Closure(): Order}>
     */
    public static function ordersTheEndOfSignalValidityLeavesAsTheyAre(): iterable
    {
        yield 'submitting' => [static fn (): Order => OrderBuilder::submitting()];
        yield 'refused by the operator' => [static fn (): Order => OrderBuilder::refused()];
        yield 'rejected' => [static fn (): Order => OrderBuilder::rejected()];
    }

    /**
     * @param  Closure(): Order  $order
     */
    #[DataProvider('ordersTheEndOfSignalValidityLeavesAsTheyAre')]
    public function test_the_end_of_signal_validity_leaves_a_submitting_or_ended_order_as_it_is(Closure $order): void
    {
        $order = $order();
        $before = $order->state();
        $recorder = new TestDomainEventRecorder;

        $changed = $order->endSignalValidity(self::validUntil(), new DateTimeImmutable(self::LAPSED_AT), $recorder);

        $this->assertFalse($changed);
        $this->assertEquals($before, $order->state());
        $this->assertNull($order->cancellationToRequest());
        $this->assertSame([], $recorder->events());
    }

    private static function validUntil(): DateTimeImmutable
    {
        return new DateTimeImmutable(TradeSignalBuilder::VALID_UNTIL);
    }
}
