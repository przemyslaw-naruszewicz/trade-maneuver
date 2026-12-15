<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Domain\TradeSignal\Enum;

/**
 * The kinds of signal outcome reached so far; cancellation by the operator adds the last one.
 */
enum SignalOutcomeType: string
{
    case SignalRejected = 'SignalRejected';
    case SignalDeclined = 'SignalDeclined';
    case OrderRejected = 'OrderRejected';
    case OrderFilled = 'OrderFilled';
    case OrderExpired = 'OrderExpired';
}
