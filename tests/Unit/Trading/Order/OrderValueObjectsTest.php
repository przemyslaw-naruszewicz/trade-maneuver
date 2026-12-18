<?php

declare(strict_types=1);

namespace Tests\Unit\Trading\Order;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TradeManeuver\Trading\Domain\Order\Enum\StatusAtBroker;
use TradeManeuver\Trading\Domain\Order\Exception\InvalidOrderValueException;
use TradeManeuver\Trading\Domain\Order\ValueObject\BrokerOrderId;
use TradeManeuver\Trading\Domain\Order\ValueObject\ExecutedQuantity;
use TradeManeuver\Trading\Domain\Order\ValueObject\OrderId;
use TradeManeuver\Trading\Domain\Order\ValueObject\OrderQuantity;
use TradeManeuver\Trading\Domain\Order\ValueObject\OrderRejection;
use TradeManeuver\Trading\Domain\Order\ValueObject\OrderStatusAtBroker;

final class OrderValueObjectsTest extends TestCase
{
    public function test_an_order_identity_is_a_uuid(): void
    {
        $this->assertSame('019a5a6e-0000-7000-8000-0000000000c1', (new OrderId('019a5a6e-0000-7000-8000-0000000000c1'))->toString());
    }

    public function test_an_order_identity_that_is_not_a_uuid_is_refused(): void
    {
        $this->expectException(InvalidOrderValueException::class);
        $this->expectExceptionMessage('The order identity "019a5a6e-0000-7000-8000-0000000000c1x" is not a UUID.');

        new OrderId('019a5a6e-0000-7000-8000-0000000000c1x');
    }

    public function test_an_order_identity_with_a_prefix_is_refused(): void
    {
        $this->expectException(InvalidOrderValueException::class);

        new OrderId('x019a5a6e-0000-7000-8000-0000000000c1');
    }

    public function test_an_order_quantity_of_one_unit_is_the_smallest(): void
    {
        $this->assertSame(1, OrderQuantity::of(1)->units());
    }

    public function test_an_order_quantity_of_zero_units_is_refused(): void
    {
        $this->expectException(InvalidOrderValueException::class);
        $this->expectExceptionMessage('The order quantity must be at least one unit, not 0.');

        OrderQuantity::of(0);
    }

    public function test_a_broker_order_identity_keeps_the_text_the_broker_gave(): void
    {
        $this->assertSame('DEMO-BROKER-ORDER-1', (new BrokerOrderId('DEMO-BROKER-ORDER-1'))->toString());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function blankBrokerOrderIdentities(): iterable
    {
        yield 'empty' => [''];
        yield 'only spaces' => ['  '];
    }

    #[DataProvider('blankBrokerOrderIdentities')]
    public function test_a_blank_broker_order_identity_is_refused(string $value): void
    {
        $this->expectException(InvalidOrderValueException::class);
        $this->expectExceptionMessage('The broker order identity must not be empty.');

        new BrokerOrderId($value);
    }

    public function test_an_answer_for_an_order_the_broker_accepted_keeps_its_broker_order_identity_and_executed_quantity(): void
    {
        $answer = OrderStatusAtBroker::cancelled(new BrokerOrderId('DEMO-BROKER-ORDER-1'), ExecutedQuantity::of(5));

        $this->assertSame(StatusAtBroker::Cancelled, $answer->status());
        $this->assertSame('DEMO-BROKER-ORDER-1', $answer->brokerOrderId()->toString());
        $this->assertSame(5, $answer->executedQuantity()->units());
    }

    public function test_an_answer_for_a_rejected_order_keeps_its_rejection_and_has_nothing_executed(): void
    {
        $answer = OrderStatusAtBroker::rejected(new OrderRejection('The broker rejects every order for the instrument.'));

        $this->assertSame(StatusAtBroker::Rejected, $answer->status());
        $this->assertSame('The broker rejects every order for the instrument.', $answer->rejection()->reason());
        $this->assertSame(0, $answer->executedQuantity()->units());
    }

    public function test_an_answer_for_an_order_the_broker_does_not_know_has_no_broker_order_identity(): void
    {
        $answer = OrderStatusAtBroker::unknown();

        $this->assertSame(StatusAtBroker::Unknown, $answer->status());
        $this->assertSame(0, $answer->executedQuantity()->units());
        $this->expectException(InvalidOrderValueException::class);
        $this->expectExceptionMessage('The broker gives an order that is unknown at the broker no broker order identity.');

        $answer->brokerOrderId();
    }

    public function test_an_answer_for_an_order_the_broker_did_not_reject_has_no_rejection(): void
    {
        $answer = OrderStatusAtBroker::open(new BrokerOrderId('DEMO-BROKER-ORDER-1'), ExecutedQuantity::none());

        $this->expectException(InvalidOrderValueException::class);
        $this->expectExceptionMessage('An order that is open at the broker has no order rejection.');

        $answer->rejection();
    }

    public function test_the_answers_of_the_broker_keep_their_status(): void
    {
        $brokerOrderId = new BrokerOrderId('DEMO-BROKER-ORDER-1');

        $this->assertSame(StatusAtBroker::Open, OrderStatusAtBroker::open($brokerOrderId, ExecutedQuantity::none())->status());
        $this->assertSame(StatusAtBroker::Filled, OrderStatusAtBroker::filled($brokerOrderId, ExecutedQuantity::of(5))->status());
    }
}
