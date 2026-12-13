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
 * The broker executed more of an order's quantity, but not all of it, so the order stays open with partial execution
 * progress. The executed quantity counts every unit executed so far.
 */
final readonly class OrderPartlyFilled
{
    public function __construct(
        public OrderId $id,
        public TradeSignalId $tradeSignalId,
        public ClientOrderId $clientOrderId,
        public BrokerOrderId $brokerOrderId,
        public ExecutedQuantity $executedQuantity,
        public DateTimeImmutable $filledAt,
    ) {}
}
