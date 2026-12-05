<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Infrastructure\Messaging;

use Closure;
use LogicException;
use TradeManeuver\Trading\Application\Port\CommandInterface;
use TradeManeuver\Trading\Application\Port\TransactionManagerInterface;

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

        $result = $this->transactionManager->transactional(static fn (): mixed => $next($command));
        $this->running = null;

        return $result;
    }
}
