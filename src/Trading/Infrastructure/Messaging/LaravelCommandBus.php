<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Infrastructure\Messaging;

use Illuminate\Bus\Dispatcher;
use Illuminate\Contracts\Container\Container;
use TradeManeuver\Trading\Application\Port\CommandBusInterface;
use TradeManeuver\Trading\Application\Port\CommandInterface;

/**
 * Sends commands through a Laravel bus dispatcher of its own. Queued jobs run through the application's dispatcher, so
 * they get neither this bus's handlers nor its transaction middleware.
 */
final readonly class LaravelCommandBus implements CommandBusInterface
{
    private Dispatcher $dispatcher;

    /**
     * @param  array<class-string<CommandInterface<mixed>>, class-string>  $handlers  each command's handler, whose handle() takes the command
     */
    public function __construct(Container $container, array $handlers, CommandTransactionMiddleware $transactionMiddleware)
    {
        $this->dispatcher = new Dispatcher($container);
        $this->dispatcher->map($handlers);
        $this->dispatcher->pipeThrough([$transactionMiddleware]);
    }

    public function dispatch(CommandInterface $command): mixed
    {
        return $this->dispatcher->dispatchNow($command);
    }
}
