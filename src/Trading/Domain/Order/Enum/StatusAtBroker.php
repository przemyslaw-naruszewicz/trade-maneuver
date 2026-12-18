<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Domain\Order\Enum;

/**
 * What the broker answers when asked for the status of an order by its client order identity: it holds the order open,
 * possibly partly filled, it filled the order completely, it cancelled the order, it rejected the order, or it does not
 * know the order.
 */
enum StatusAtBroker: string
{
    case Open = 'open';
    case Filled = 'filled';
    case Cancelled = 'cancelled';
    case Rejected = 'rejected';
    case Unknown = 'unknown';
}
