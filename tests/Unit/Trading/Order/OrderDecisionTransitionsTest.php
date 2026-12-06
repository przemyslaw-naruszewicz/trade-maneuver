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
use Throwable;
use TradeManeuver\Trading\Domain\Order\Enum\OrderStatus;
use TradeManeuver\Trading\Domain\Order\Event\OrderApproved;
use TradeManeuver\Trading\Domain\Order\Event\OrderRefused;
use TradeManeuver\Trading\Domain\Order\Exception\OrderNotAwaitingApprovalException;
use TradeManeuver\Trading\Domain\Order\Order;
use TradeManeuver\Trading\Domain\Order\ValueObject\LimitPrice;

/**
 * The operator's decisions are allowed only on an order awaiting approval: approval makes it approved, and refusal
 * ends it as refused by the operator.
 */
final class OrderDecisionTransitionsTest extends TestCase
{
    private const string DECIDED_AT = '2026-11-09T11:00:00.250000Z';

    public function test_an_order_awaiting_approval_can_be_approved(): void
    {
        $order = OrderBuilder::awaitingApproval();
        $recorder = new TestDomainEventRecorder;

        $order->approve(LimitPrice::of('10.50', 'EUR'), new DateTimeImmutable(TradeSignalBuilder::VALID_UNTIL), new DateTimeImmutable(self::DECIDED_AT), $recorder);

        $state = $order->state();
        $this->assertSame(OrderStatus::Approved, $state->status);
        $this->assertNull($state->endedAt, 'An approved order has not ended.');
        $events = $recorder->events();
        $this->assertCount(1, $events);
        $event = $events[0];
        $this->assertInstanceOf(OrderApproved::class, $event);
        $this->assertSame(OrderBuilder::ID, $event->id->toString());
        $this->assertSame(TradeSignalBuilder::ID, $event->tradeSignalId->toString());
        $this->assertSame('10.20', $event->previousLimitPrice->amount());
        $this->assertSame('10.50', $event->limitPrice->amount());
        $this->assertSame(98, $event->previousQuantity->units());
        $this->assertSame(95, $event->quantity->units());
        $this->assertSame(self::DECIDED_AT, $event->approvedAt->format('Y-m-d\TH:i:s.u\Z'));
    }

    public function test_an_order_awaiting_approval_can_be_refused_which_ends_it(): void
    {
        $order = OrderBuilder::awaitingApproval();
        $recorder = new TestDomainEventRecorder;

        $order->refuse(new DateTimeImmutable(self::DECIDED_AT), $recorder);

        $state = $order->state();
        $this->assertSame(OrderStatus::RefusedByOperator, $state->status);
        $this->assertSame('10.20', $state->limitPrice->amount());
        $this->assertSame(98, $state->quantity->units());
        $this->assertNotNull($state->endedAt);
        $this->assertSame(self::DECIDED_AT, $state->endedAt->format('Y-m-d\TH:i:s.u\Z'));
        $events = $recorder->events();
        $this->assertCount(1, $events);
        $event = $events[0];
        $this->assertInstanceOf(OrderRefused::class, $event);
        $this->assertSame(OrderBuilder::ID, $event->id->toString());
        $this->assertSame(TradeSignalBuilder::ID, $event->tradeSignalId->toString());
        $this->assertSame('10.20', $event->limitPrice->amount());
        $this->assertSame(98, $event->quantity->units());
        $this->assertSame(self::DECIDED_AT, $event->refusedAt->format('Y-m-d\TH:i:s.u\Z'));
    }

    /**
     * @return iterable<string, array{Closure(Order, TestDomainEventRecorder): void, Closure(Order, TestDomainEventRecorder): void}>
     */
    public static function decisionsAfterADecision(): iterable
    {
        $approve = static fn (Order $order, TestDomainEventRecorder $recorder) => $order->approve(null, new DateTimeImmutable(TradeSignalBuilder::VALID_UNTIL), new DateTimeImmutable(self::DECIDED_AT), $recorder);
        $refuse = static fn (Order $order, TestDomainEventRecorder $recorder) => $order->refuse(new DateTimeImmutable(self::DECIDED_AT), $recorder);

        yield 'approving an approved order' => [$approve, $approve];
        yield 'refusing an approved order' => [$approve, $refuse];
        yield 'approving a refused order' => [$refuse, $approve];
        yield 'refusing a refused order' => [$refuse, $refuse];
    }

    /**
     * @param  Closure(Order, TestDomainEventRecorder): void  $firstDecision
     * @param  Closure(Order, TestDomainEventRecorder): void  $secondDecision
     */
    #[DataProvider('decisionsAfterADecision')]
    public function test_an_order_that_is_no_longer_awaiting_approval_cannot_be_decided_again_and_records_nothing(Closure $firstDecision, Closure $secondDecision): void
    {
        $order = OrderBuilder::awaitingApproval();
        $firstDecision($order, new TestDomainEventRecorder);
        $decided = $order->state();
        $recorder = new TestDomainEventRecorder;

        $refusal = null;
        try {
            $secondDecision($order, $recorder);
        } catch (Throwable $caught) {
            $refusal = $caught;
        }

        $this->assertInstanceOf(OrderNotAwaitingApprovalException::class, $refusal);
        $this->assertEquals($decided, $order->state());
        $this->assertSame([], $recorder->events());
    }
}
