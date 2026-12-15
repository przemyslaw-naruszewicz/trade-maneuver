<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Domain\Order\Event;

use DateTimeImmutable;
use TradeManeuver\Trading\Domain\Order\Enum\CancellationReason;
use TradeManeuver\Trading\Domain\Order\ValueObject\BrokerOrderId;
use TradeManeuver\Trading\Domain\Order\ValueObject\ClientOrderId;
use TradeManeuver\Trading\Domain\Order\ValueObject\OrderId;
use TradeManeuver\Trading\Domain\TradeSignal\ValueObject\TradeSignalId;

/**
 * An open order is cancelling for the reason given: Trade Maneuver asks the broker to cancel its remainder, and the
 * broker has not yet confirmed the cancellation.
 */
final readonly class OrderCancellationStarted
{
    public function __construct(
        public OrderId $id,
        public TradeSignalId $tradeSignalId,
        public ClientOrderId $clientOrderId,
        public BrokerOrderId $brokerOrderId,
        public CancellationReason $reason,
        public DateTimeImmutable $startedAt,
    ) {}
}
