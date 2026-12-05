<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Infrastructure\Messaging;

use Closure;
use LogicException;
use TradeManeuver\Trading\Application\Port\CommandInterface;
use TradeManeuver\Trading\Application\Port\TransactionManagerInterface;

/**
 * The command bus's pipe: runs each command in one transaction, committed when the handler returns and rolled back when
 * it throws. It tracks the commands it runs, not the connection's transaction level, so it refuses a command sent from
 * a running command but runs one inside a transaction that no command opened, such as a test's.
 */
final class CommandTransactionMiddleware
{
    /** @var CommandInterface<mixed>|null */
    private ?CommandInterface $running = null;

    public function __construct(private readonly TransactionManagerInterface $transactionManager) {}

    /**
     * @param  CommandInterface<mixed>  $command
     * @param  Closure(CommandInterface<mixed>): mixed  $next
     */
    public function handle(CommandInterface $command, Closure $next): mixed
    {
        if ($this->running !== null) {
            throw new LogicException(sprintf('%s is refused: another command is still running, %s.', $command::class, $this->running::class));
        }
        $this->running = $command;

        try {
            return $this->transactionManager->transactional(static fn (): mixed => $next($command));
        } finally {
            $this->running = null;
        }
    }
}
