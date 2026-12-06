<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Infrastructure\Messaging;

use TradeManeuver\Trading\Domain\DomainEventRecorderInterface;

final class InMemoryDomainEventRecorder implements DomainEventRecorderInterface
{
    public function record(object $event): void {}
}
