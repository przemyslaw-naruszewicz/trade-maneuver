<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Application\Order\Query\Dto;

use TradeManeuver\Trading\Domain\Order\ValueObject\OrderId;
use TradeManeuver\Trading\Domain\TradeSignal\ValueObject\Mic;
use TradeManeuver\Trading\Domain\TradeSignal\ValueObject\TradeSignalId;

/**
 * An order with its trade signal and the exchange of its instrument, whose trading sessions decide when the order is
 * submitted.
 */
final readonly class OrderDto
{
    public function __construct(
        public OrderId $id,
        public TradeSignalId $tradeSignalId,
        public Mic $exchange,
    ) {}
}
