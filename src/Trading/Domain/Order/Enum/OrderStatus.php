<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Domain\Order\Enum;

/**
 * The order statuses. Submitting means that the submission intent is recorded but the broker's acceptance is not yet
 * confirmed, open that the broker accepted the order, and cancelling that Trade Maneuver asked the broker to cancel the
 * remainder of an open order and the broker has not yet confirmed it. Filled, a terminal status, means that the broker
 * executed the entire quantity, expired that the broker cancelled the remainder after the signal validity ended,
 * lapsed that the signal validity ended before the order was submitted or while the broker did not know it, and
 * cancelled that the broker cancelled the order on its own.
 */
enum OrderStatus: string
{
    case AwaitingApproval = 'awaiting_approval';
    case Approved = 'approved';
    case Submitting = 'submitting';
    case Open = 'open';
    case Cancelling = 'cancelling';
    case RefusedByOperator = 'refused_by_operator';
    case Filled = 'filled';
    case Rejected = 'rejected';
    case Expired = 'expired';
    case Lapsed = 'lapsed';
    case Cancelled = 'cancelled';
}
