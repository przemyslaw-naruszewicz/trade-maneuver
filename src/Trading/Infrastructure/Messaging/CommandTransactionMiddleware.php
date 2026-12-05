<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Infrastructure\Messaging;

use Closure;
use TradeManeuver\Trading\Application\Port\CommandInterface;
use TradeManeuver\Trading\Application\Port\TransactionManagerInterface;

final class CommandTransactionMiddleware
{
    public function __construct(private readonly TransactionManagerInterface $transactionManager) {}

    /**
     * @param  CommandInterface<mixed>  $command
     * @param  Closure(CommandInterface<mixed>): mixed  $next
     */
    public function handle(CommandInterface $command, Closure $next): mixed
    {
        return $this->transactionManager->transactional(static fn (): mixed => $next($command));
    }
}
