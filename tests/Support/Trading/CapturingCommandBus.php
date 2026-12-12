<?php

declare(strict_types=1);

namespace Tests\Support\Trading;

use RuntimeException;
use TradeManeuver\Trading\Application\Port\CommandBusInterface;
use TradeManeuver\Trading\Application\Port\CommandInterface;

/**
 * Captures the commands a broker gateway adapter sends, without handling them, so adapter tests stay at the adapter's
 * own boundary. It can fail the next commands, as a command that the application refuses does.
 */
final class CapturingCommandBus implements CommandBusInterface
{
    public const string FAILURE = 'The command failed for the test.';

    /** @var list<CommandInterface<mixed>> */
    public array $commands = [];

    private int $commandsToFail = 0;

    public function failNextCommands(int $count): void
    {
        $this->commandsToFail = $count;
    }

    /**
     * @template TResult
     *
     * @param  CommandInterface<TResult>  $command
     * @return TResult
     */
    public function dispatch(CommandInterface $command): mixed
    {
        if ($this->commandsToFail > 0) {
            $this->commandsToFail--;

            throw new RuntimeException(self::FAILURE);
        }
        $this->commands[] = $command;
        // The commands of broker events return nothing.
        /** @var TResult $nothing */
        $nothing = null;

        return $nothing;
    }
}
