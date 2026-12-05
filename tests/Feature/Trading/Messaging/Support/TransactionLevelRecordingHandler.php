<?php

declare(strict_types=1);

namespace Tests\Feature\Trading\Messaging\Support;

use Illuminate\Database\ConnectionInterface;

/**
 * Stands in for a command handler and notes the transaction level that the handler would run at.
 */
final readonly class TransactionLevelRecordingHandler
{
    public function __construct(
        private ConnectionInterface $connection,
        private TransactionLevels $levels,
    ) {}

    public function handle(object $command): void
    {
        $this->levels->seen[] = $this->connection->transactionLevel();
    }
}
