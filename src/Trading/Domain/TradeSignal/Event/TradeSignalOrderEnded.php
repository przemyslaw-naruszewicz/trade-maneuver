<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Domain\TradeSignal\Event;

use TradeManeuver\Trading\Domain\InvestmentConfiguration\ValueObject\AnalyticsApplicationId;
use TradeManeuver\Trading\Domain\Order\ValueObject\ExecutedQuantity;
use TradeManeuver\Trading\Domain\TradeSignal\ValueObject\SignalOutcome;
use TradeManeuver\Trading\Domain\TradeSignal\ValueObject\TradeSignalId;

/**
 * A trade signal ended with the signal outcome of its order's ending, such as an order fill, and the quantity the
 * broker executed for the order.
 */
final readonly class TradeSignalOrderEnded
{
    public function __construct(
        public TradeSignalId $id,
        public AnalyticsApplicationId $source,
        public SignalOutcome $outcome,
        public ExecutedQuantity $executedQuantity,
    ) {}
}
