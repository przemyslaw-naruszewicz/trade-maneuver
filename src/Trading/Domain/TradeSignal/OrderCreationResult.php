<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Domain\TradeSignal;

use TradeManeuver\Trading\Domain\Order\NewOrder;
use TradeManeuver\Trading\Domain\TradeSignal\Event\TradeSignalDeclined;

/**
 * What creating the order of a trade signal led to: either the new order with `OrderCreated`, or no order and the
 * trade signal's decline.
 */
final readonly class OrderCreationResult
{
    private function __construct(
        public ?NewOrder $newOrder,
        public ?TradeSignalDeclined $declined,
    ) {}

    public static function ofOrder(NewOrder $newOrder): self
    {
        return new self($newOrder, null);
    }

    public static function ofDecline(TradeSignalDeclined $declined): self
    {
        return new self(null, $declined);
    }
}
