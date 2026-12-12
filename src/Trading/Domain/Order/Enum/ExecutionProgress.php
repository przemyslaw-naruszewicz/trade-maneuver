<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Domain\Order\Enum;

/**
 * How much of an order's quantity the broker has executed, tracked together with the executed quantity: none, or
 * complete when the broker executed the entire quantity.
 */
enum ExecutionProgress: string
{
    case None = 'none';
    case Partial = 'partial';
    case Complete = 'complete';
}
