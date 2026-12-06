<?php

declare(strict_types=1);

namespace Tests\Unit\Trading\Support;

use TradeManeuver\Trading\Domain\DomainEventRecorderInterface;

/**
 * Keeps every recorded domain event, in the order of recording, for a test to assert on.
 */
final class TestDomainEventRecorder implements DomainEventRecorderInterface
{
    /** @var list<object> */
    private array $events = [];

    public function record(object $event): void
    {
        $this->events[] = $event;
    }

    /**
     * @return list<object>
     */
    public function events(): array
    {
        return $this->events;
    }
}
