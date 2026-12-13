<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Domain\Order\Enum;

/**
 * The order statuses reached so far. Submitting means that the submission intent is recorded but the broker's
 * acceptance is not yet confirmed, and open that the broker accepted the order. Filled, a terminal status, means that
 * the broker executed the entire quantity.
 */
enum OrderStatus: string
{
    case AwaitingApproval = 'awaiting_approval';
    case Approved = 'approved';
    case Submitting = 'submitting';
    case Open = 'open';
    case RefusedByOperator = 'refused_by_operator';
    case Filled = 'filled';
    case Rejected = 'rejected';
}
