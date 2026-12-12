<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Domain\Order\Event;

use DateTimeImmutable;
use TradeManeuver\Trading\Domain\Order\ValueObject\BrokerOrderId;
use TradeManeuver\Trading\Domain\Order\ValueObject\ClientOrderId;
use TradeManeuver\Trading\Domain\Order\ValueObject\OrderId;
use TradeManeuver\Trading\Domain\TradeSignal\ValueObject\TradeSignalId;

/**
 * The broker accepted a submitted order, which is open at the broker under the broker order identity.
 */
final readonly class OrderAccepted
{
    public function __construct(
        public OrderId $id,
        public TradeSignalId $tradeSignalId,
        public ClientOrderId $clientOrderId,
        public BrokerOrderId $brokerOrderId,
        public DateTimeImmutable $acceptedAt,
    ) {}
}
