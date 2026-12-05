<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Domain\Order;

use TradeManeuver\Trading\Domain\Order\Event\OrderCreated;

/**
 * A new order together with the event of its creation, which the use case dispatches after adding the order.
 */
final readonly class NewOrder
{
    public function __construct(
        public Order $order,
        public OrderCreated $event,
    ) {}
}
