<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Infrastructure\Messaging;

use Closure;
use LogicException;
use TradeManeuver\Trading\Application\Port\CommandInterface;
use TradeManeuver\Trading\Application\Port\DomainEventBusInterface;
use TradeManeuver\Trading\Application\Port\TransactionManagerInterface;

/**
 * The command bus's pipe: runs each command in one transaction with a frame of the recorder open. After the handler
 * returns, it dispatches the events the command recorded, with the command's audit context, and commits; when anything
 * throws, it rolls back. Either way it closes the frame, which discards the events. The open frame is its record of
 * the running command, not the connection's transaction level, so it refuses a command sent from a running command but
 * runs one inside a transaction that no command opened, such as a test's.
 */
final readonly class CommandTransactionMiddleware
{
    public function __construct(
        private TransactionManagerInterface $transactionManager,
        private InMemoryDomainEventRecorder $recorder,
        private DomainEventBusInterface $domainEventBus,
    ) {}

    /**
     * @param  CommandInterface<mixed>  $command
     * @param  Closure(CommandInterface<mixed>): mixed  $next
     *
     * @throws LogicException when another command is still running
     */
    public function handle(CommandInterface $command, Closure $next): mixed
    {
        $this->recorder->openFrame($command::class);

        try {
            return $this->transactionManager->transactional(function () use ($command, $next): mixed {
                $result = $next($command);
                $this->domainEventBus->dispatch($command->auditContext(), ...$this->recorder->frameEvents());

                return $result;
            });
        } finally {
            $this->recorder->closeFrame();
        }
    }
}
