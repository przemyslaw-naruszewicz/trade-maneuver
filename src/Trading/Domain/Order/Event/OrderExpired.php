<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Domain\Order\Event;

use DateTimeImmutable;
use TradeManeuver\Trading\Domain\Order\ValueObject\BrokerOrderId;
use TradeManeuver\Trading\Domain\Order\ValueObject\ClientOrderId;
use TradeManeuver\Trading\Domain\Order\ValueObject\ExecutedQuantity;
use TradeManeuver\Trading\Domain\Order\ValueObject\OrderId;
use TradeManeuver\Trading\Domain\TradeSignal\ValueObject\TradeSignalId;

/**
 * The broker confirmed the cancellation of the remainder of an order whose signal validity ended, which ends the order
 * as expired with the quantity the broker executed, which may be zero.
 */
final readonly class OrderExpired
{
    public function __construct(
        public OrderId $id,
        public TradeSignalId $tradeSignalId,
        public ClientOrderId $clientOrderId,
        public BrokerOrderId $brokerOrderId,
        public ExecutedQuantity $executedQuantity,
        public DateTimeImmutable $expiredAt,
    ) {}
}
