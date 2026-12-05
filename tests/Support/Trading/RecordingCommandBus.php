<?php

declare(strict_types=1);

namespace Tests\Support\Trading;

use TradeManeuver\Trading\Application\Port\CommandBusInterface;
use TradeManeuver\Trading\Application\Port\CommandInterface;

/**
 * Notes each command's actor and hands the command on to the application's command bus.
 */
final class RecordingCommandBus implements CommandBusInterface
{
    /** @var list<string> */
    public array $actors = [];

    public function __construct(private readonly CommandBusInterface $commandBus) {}

    public function dispatch(CommandInterface $command): mixed
    {
        $this->actors[] = $command->auditContext()->actor;

        return $this->commandBus->dispatch($command);
    }
}
