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
use TradeManeuver\Trading\Domain\Order\Exception\OrderNotCancellableException;
use TradeManeuver\Trading\Domain\Order\Order;
use TradeManeuver\Trading\Domain\Order\ValueObject\ExecutedQuantity;

/**
 * The operator cancels only an approved or open order. An order awaiting approval is refused instead, a submitting one
 * waits until its submission is resolved, and a cancelling or terminal one is past cancellation.
 */
final class OrderCancellationRefusalTest extends TestCase
{
    private const string CANCELLED_AT = '2026-11-09T12:00:00Z';

    /**
     * @return iterable<string, array{Closure(): Order}>
     */
    public static function ordersTheOperatorCannotCancel(): iterable
    {
        yield 'awaiting approval' => [static fn (): Order => OrderBuilder::awaitingApproval()];
        yield 'submitting' => [static fn (): Order => OrderBuilder::submitting()];
        yield 'cancelling at the end of signal validity' => [static fn (): Order => OrderBuilder::cancelling(40)];
        yield 'cancelling because the operator cancelled it' => [static fn (): Order => OrderBuilder::cancellingByOperator(40)];
        yield 'refused by the operator' => [static fn (): Order => OrderBuilder::refused()];
        yield 'rejected' => [static fn (): Order => OrderBuilder::rejected()];
        yield 'filled' => [static function (): Order {
            $order = OrderBuilder::open();
            $order->recordFill(ExecutedQuantity::of(95), new DateTimeImmutable(OrderBuilder::ACCEPTED_AT), new TestDomainEventRecorder);

            return $order;
        }];
        yield 'expired' => [static function (): Order {
            $order = OrderBuilder::cancelling(40);
            $order->confirmCancellation(ExecutedQuantity::of(40), new DateTimeImmutable('2026-11-10T16:00:05Z'), new TestDomainEventRecorder);

            return $order;
        }];
        yield 'lapsed' => [static function (): Order {
            $order = OrderBuilder::approved();
            $order->endSignalValidity(new DateTimeImmutable(TradeSignalBuilder::VALID_UNTIL), new DateTimeImmutable(TradeSignalBuilder::VALID_UNTIL), new TestDomainEventRecorder);

            return $order;
        }];
        yield 'cancelled by the operator' => [static function (): Order {
            $order = OrderBuilder::approved();
            $order->cancel(new DateTimeImmutable(TradeSignalBuilder::VALID_UNTIL), new DateTimeImmutable(OrderBuilder::OPERATOR_CANCELLED_AT), new TestDomainEventRecorder);

            return $order;
        }];
        yield 'cancelled by the broker' => [static function (): Order {
            $order = OrderBuilder::open();
            $order->recordCancellationByBroker(ExecutedQuantity::of(5), new DateTimeImmutable(OrderBuilder::OPERATOR_CANCELLED_AT), new TestDomainEventRecorder);

            return $order;
        }];
    }

    /**
     * @param  Closure(): Order  $order
     */
    #[DataProvider('ordersTheOperatorCannotCancel')]
    public function test_the_operator_cannot_cancel_an_order_that_is_neither_approved_nor_open(Closure $order): void
    {
        $order = $order();
        $before = $order->state();
        $recorder = new TestDomainEventRecorder;

        try {
            $order->cancel(new DateTimeImmutable(TradeSignalBuilder::VALID_UNTIL), new DateTimeImmutable(self::CANCELLED_AT), $recorder);
            $this->fail(sprintf('The cancellation of an order that is %s was expected to be refused.', $before->status->value));
        } catch (OrderNotCancellableException $refusal) {
            $this->assertSame(sprintf('Only an approved or open order can be cancelled, and the order "%s" is %s.', OrderBuilder::ID, $before->status->value), $refusal->getMessage());
        }

        $this->assertEquals($before, $order->state());
        $this->assertSame([], $recorder->events());
    }
}
