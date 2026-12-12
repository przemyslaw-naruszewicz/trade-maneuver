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
use TradeManeuver\Trading\Domain\Order\Event\OrderRejected;
use TradeManeuver\Trading\Domain\Order\Exception\InvalidOrderTransitionException;
use TradeManeuver\Trading\Domain\Order\Exception\InvalidOrderValueException;
use TradeManeuver\Trading\Domain\Order\Order;
use TradeManeuver\Trading\Domain\Order\ValueObject\OrderRejection;

/**
 * The broker's refusal to accept a submitted order, which ends the order as rejected.
 */
final class OrderRejectionTest extends TestCase
{
    private const string REJECTED_AT = '2026-11-09T11:00:02.500000Z';

    private const string REASON = 'The simulated broker rejects every order for this instrument.';

    public function test_the_broker_rejection_of_a_submitting_order_ends_it_as_rejected(): void
    {
        $order = OrderBuilder::submitting();
        $recorder = new TestDomainEventRecorder;

        $order->reject(new OrderRejection(self::REASON), new DateTimeImmutable(self::REJECTED_AT), $recorder);

        $state = $order->state();
        $this->assertSame(OrderStatus::Rejected, $state->status);
        $this->assertSame(self::REJECTED_AT, $state->endedAt?->format('Y-m-d\TH:i:s.u\Z'));
        $this->assertNull($state->brokerOrderId, 'A rejected order has no broker order identity.');
        $this->assertSame(ExecutionProgress::None, $state->executionProgress);
        $this->assertSame(0, $state->executedQuantity->units());
        $events = $recorder->events();
        $this->assertCount(1, $events);
        $event = $events[0];
        $this->assertInstanceOf(OrderRejected::class, $event);
        $this->assertSame(OrderBuilder::ID, $event->id->toString());
        $this->assertSame(TradeSignalBuilder::ID, $event->tradeSignalId->toString());
        $this->assertSame('tm-'.OrderBuilder::ID, $event->clientOrderId->toString());
        $this->assertSame(self::REASON, $event->rejection->reason());
        $this->assertSame(self::REJECTED_AT, $event->rejectedAt->format('Y-m-d\TH:i:s.u\Z'));
    }

    public function test_a_rejection_for_the_tick_size_ends_the_order_as_rejected_like_any_other(): void
    {
        $order = OrderBuilder::submitting();

        $order->reject(new OrderRejection('The limit price does not match the tick size of the instrument.'), new DateTimeImmutable(self::REJECTED_AT), new TestDomainEventRecorder);

        $this->assertSame(OrderStatus::Rejected, $order->state()->status);
    }

    /**
     * @return iterable<string, array{Closure(): Order}>
     */
    public static function ordersThatAreNotSubmitting(): iterable
    {
        yield 'awaiting approval' => [static fn (): Order => OrderBuilder::awaitingApproval()];
        yield 'approved' => [static fn (): Order => OrderBuilder::approved()];
        yield 'open' => [static fn (): Order => OrderBuilder::open()];
        yield 'refused by the operator' => [static fn (): Order => OrderBuilder::refused()];
        yield 'rejected' => [static fn (): Order => OrderBuilder::rejected()];
    }

    /**
     * @param  Closure(): Order  $order
     */
    #[DataProvider('ordersThatAreNotSubmitting')]
    public function test_only_a_submitting_order_can_be_rejected(Closure $order): void
    {
        $order = $order();
        $before = $order->state();
        $recorder = new TestDomainEventRecorder;

        try {
            $order->reject(new OrderRejection(self::REASON), new DateTimeImmutable(self::REJECTED_AT), $recorder);
            $this->fail('Only a submitting order was expected to be rejected.');
        } catch (InvalidOrderTransitionException $refusal) {
            $this->assertSame(sprintf('Only a submitting order can be rejected by the broker, and the order "%s" is %s.', OrderBuilder::ID, $before->status->value), $refusal->getMessage());
        }

        $this->assertEquals($before, $order->state());
        $this->assertSame([], $recorder->events());
    }

    public function test_an_order_rejection_needs_a_reason(): void
    {
        $this->expectException(InvalidOrderValueException::class);
        $this->expectExceptionMessage('The reason of an order rejection must not be empty.');

        new OrderRejection(' ');
    }
}
