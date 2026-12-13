<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Domain\TradeSignal\Enum;

/**
 * The kinds of signal outcome reached so far; the end of signal validity and cancellation add the others.
 */
enum SignalOutcomeType: string
{
    case SignalRejected = 'SignalRejected';
    case SignalDeclined = 'SignalDeclined';
    case OrderRejected = 'OrderRejected';
    case OrderFilled = 'OrderFilled';
}
