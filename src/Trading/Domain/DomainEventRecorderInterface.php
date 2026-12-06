<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Domain;

/**
 * Takes each domain event when the aggregate behavior that records it happens. An aggregate gets the recorder as the
 * last argument of the operation and keeps no events of its own.
 */
interface DomainEventRecorderInterface
{
    public function record(object $event): void;
}
