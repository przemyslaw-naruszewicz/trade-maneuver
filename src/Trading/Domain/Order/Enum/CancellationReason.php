<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Domain\Order\Enum;

/**
 * Why Trade Maneuver asked the broker to cancel an order. It decides how the order ends once the broker confirms the
 * cancellation: the end of signal validity of its trade signal makes it expired, and the operator's cancellation makes
 * it cancelled.
 */
enum CancellationReason: string
{
    case EndOfSignalValidity = 'end_of_signal_validity';
    case Operator = 'operator';
}
