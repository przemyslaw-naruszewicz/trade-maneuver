<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Domain\TradeSignal\Enum;

/**
 * The kinds of signal outcome. `OrderCancelled` ends a trade signal whose order was cancelled before it filled
 * completely, with the quantity executed until then.
 */
enum SignalOutcomeType: string
{
    case SignalRejected = 'SignalRejected';
    case SignalDeclined = 'SignalDeclined';
    case OrderRejected = 'OrderRejected';
    case OrderFilled = 'OrderFilled';
    case OrderExpired = 'OrderExpired';
    case OrderCancelled = 'OrderCancelled';
}
