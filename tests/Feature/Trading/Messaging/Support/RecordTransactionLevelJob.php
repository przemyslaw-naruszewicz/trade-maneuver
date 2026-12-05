<?php

declare(strict_types=1);

namespace Tests\Feature\Trading\Messaging\Support;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Foundation\Queue\Queueable;

/**
 * A queued job that notes the transaction level of the connection it runs on.
 */
final class RecordTransactionLevelJob implements ShouldQueue
{
    use Queueable;

    public function handle(ConnectionInterface $connection, TransactionLevels $levels): void
    {
        $levels->seen[] = $connection->transactionLevel();
    }
}
