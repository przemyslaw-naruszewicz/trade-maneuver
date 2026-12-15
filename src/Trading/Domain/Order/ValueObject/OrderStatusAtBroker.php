<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Domain\Order\ValueObject;

use TradeManeuver\Trading\Domain\Order\Enum\StatusAtBroker;

/**
 * The broker's answer to a status query for an order by its client order identity. An order the broker accepted has
 * the broker order identity and the quantity the broker executed for it, a rejected order has the order rejection, and
 * an order the broker does not know has neither.
 */
final readonly class OrderStatusAtBroker
{
    private function __construct(
        public StatusAtBroker $status,
        public ?BrokerOrderId $brokerOrderId,
        public ExecutedQuantity $executedQuantity,
        public ?OrderRejection $rejection,
    ) {}

    public static function open(BrokerOrderId $brokerOrderId, ExecutedQuantity $executedQuantity): self
    {
        return new self(StatusAtBroker::Open, $brokerOrderId, $executedQuantity, null);
    }

    public static function filled(BrokerOrderId $brokerOrderId, ExecutedQuantity $executedQuantity): self
    {
        return new self(StatusAtBroker::Filled, $brokerOrderId, $executedQuantity, null);
    }

    public static function cancelled(BrokerOrderId $brokerOrderId, ExecutedQuantity $executedQuantity): self
    {
        return new self(StatusAtBroker::Cancelled, $brokerOrderId, $executedQuantity, null);
    }

    public static function rejected(OrderRejection $rejection): self
    {
        return new self(StatusAtBroker::Rejected, null, ExecutedQuantity::none(), $rejection);
    }

    public static function unknown(): self
    {
        return new self(StatusAtBroker::Unknown, null, ExecutedQuantity::none(), null);
    }
}
