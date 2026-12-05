<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Infrastructure\Messaging;

use Illuminate\Contracts\Container\Container;
use TradeManeuver\Trading\Application\Port\CommandBusInterface;
use TradeManeuver\Trading\Application\Port\CommandInterface;

final readonly class LaravelCommandBus implements CommandBusInterface
{
    /**
     * @param  array<class-string<CommandInterface<mixed>>, class-string>  $handlers
     */
    public function __construct(Container $container, array $handlers, CommandTransactionMiddleware $transactions) {}

    public function dispatch(CommandInterface $command): mixed
    {
        return null;
    }
}
