<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Infrastructure\Broker;

/**
 * The scripted behavior that the catalogue gives an instrument of the simulated broker. It alone decides whether and
 * how much an accepted order fills, so the same instrument always ends the same way.
 */
enum SimulatedOrderBehavior: string
{
    /** Accepted, then completely filled at the order's limit price. */
    case FillCompletely = 'fill_completely';

    /**
     * Accepted, then filled by 12 units at the first step and 4 more at the second, each fill capped so that at least
     * one unit stays open; the remainder stays open.
     */
    case FillPartly = 'fill_partly';

    /** Accepted and never filled, so the whole order stays open. */
    case NeverFill = 'never_fill';

    /** Rejected on submission, so the order is never open. */
    case Reject = 'reject';

    /**
     * Accepted, but the response to the submission is lost, so the submission fails as a timeout does; completely
     * filled at the order's limit price only at the first step after a status query has found the order.
     */
    case LoseSubmissionResponse = 'lose_submission_response';

    /**
     * Accepted, then filled by 5 units at the first step, capped so that at least one unit stays open, and cancelled
     * by the broker on its own at the second step, outside Trade Maneuver.
     */
    case FillPartlyThenCancel = 'fill_partly_then_cancel';
}
