<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Domain\Order\Event;

use DateTimeImmutable;
use TradeManeuver\Trading\Domain\Order\Enum\OrderStatus;
use TradeManeuver\Trading\Domain\Order\ValueObject\ClientOrderId;
use TradeManeuver\Trading\Domain\Order\ValueObject\OrderId;
use TradeManeuver\Trading\Domain\TradeSignal\ValueObject\TradeSignalId;

/**
 * The signal validity of an order's trade signal ended before the order was submitted, so the order lapsed from the
 * status it had, awaiting approval or approved.
 */
final readonly class OrderLapsed
{
    public function __construct(
        public OrderId $id,
        public TradeSignalId $tradeSignalId,
        public OrderStatus $previousStatus,
        public DateTimeImmutable $lapsedAt,
        public ?ClientOrderId $clientOrderId,
    ) {}
}
