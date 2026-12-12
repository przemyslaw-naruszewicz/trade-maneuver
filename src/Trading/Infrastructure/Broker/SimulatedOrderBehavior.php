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

    case FillPartly = 'fill_partly';

    /** Rejected on submission, so the order is never open. */
    case Reject = 'reject';
}
