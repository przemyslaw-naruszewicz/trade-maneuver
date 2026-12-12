<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Infrastructure\Broker;

use TradeManeuver\Trading\Application\Port\CommandBusInterface;

final readonly class SimulatedBrokerStep
{
    public function __construct(private CommandBusInterface $commandBus) {}

    public function advance(): void {}
}
