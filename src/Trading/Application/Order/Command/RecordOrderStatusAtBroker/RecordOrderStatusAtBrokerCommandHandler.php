<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Application\Order\Command\RecordOrderStatusAtBroker;

final readonly class RecordOrderStatusAtBrokerCommandHandler
{
    public function handle(RecordOrderStatusAtBrokerCommand $command): bool
    {
        return false;
    }
}
