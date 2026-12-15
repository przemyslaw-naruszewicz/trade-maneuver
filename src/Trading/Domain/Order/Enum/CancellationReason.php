<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Domain\Order\Enum;

/**
 * Why Trade Maneuver asked the broker to cancel an order: so far only because the signal validity of its trade signal
 * ended, which makes the order expired once the broker confirms the cancellation.
 */
enum CancellationReason: string
{
    case EndOfSignalValidity = 'end_of_signal_validity';
}
