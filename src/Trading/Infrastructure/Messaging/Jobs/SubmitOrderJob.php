<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Infrastructure\Messaging\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use TradeManeuver\Trading\Application\Workflow\OrderSubmission\OrderSubmissionOrchestrator;
use TradeManeuver\Trading\Domain\Order\ValueObject\OrderId;

/**
 * Submits one approved order to the broker. The job is queued on the `database` connection in the approval
 * transaction, so it commits or rolls back with the approval, and a crash after the commit leaves the job to run later.
 * A job that runs again, after a failed attempt or a crashed worker, never submits the order a second time: the
 * orchestrator submits only an approved order, and the first attempt already made it submitting.
 */
final class SubmitOrderJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 10;

    public int $backoff = 30;

    public function __construct(public readonly string $orderId)
    {
        $this->onConnection('database');
    }

    public function handle(OrderSubmissionOrchestrator $orchestrator): void
    {
        $orchestrator->submit(new OrderId($this->orderId));
    }
}
