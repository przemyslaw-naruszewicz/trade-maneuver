<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Application\Order\Query\Dto;

use TradeManeuver\Trading\Domain\Order\ValueObject\OrderId;
use TradeManeuver\Trading\Domain\TradeSignal\ValueObject\Mic;

/**
 * An order with the exchange of its instrument, whose trading sessions decide when the order is submitted.
 */
final readonly class OrderDto
{
    public function __construct(
        public OrderId $id,
        public Mic $exchange,
    ) {}
}
