<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Domain\Order\Event;

use DateTimeImmutable;
use TradeManeuver\Trading\Domain\Order\ValueObject\ClientOrderId;
use TradeManeuver\Trading\Domain\Order\ValueObject\OrderId;
use TradeManeuver\Trading\Domain\TradeSignal\ValueObject\TradeSignalId;

/**
 * The intent to submit an approved order to the broker under its client order identity is recorded; the broker's
 * acceptance is not yet confirmed.
 */
final readonly class OrderSubmissionStarted
{
    public function __construct(
        public OrderId $id,
        public TradeSignalId $tradeSignalId,
        public ClientOrderId $clientOrderId,
        public DateTimeImmutable $startedAt,
    ) {}
}
