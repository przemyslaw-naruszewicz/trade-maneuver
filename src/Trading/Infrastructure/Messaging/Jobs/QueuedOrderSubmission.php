<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Infrastructure\Messaging\Jobs;

use Illuminate\Contracts\Bus\Dispatcher;
use TradeManeuver\Trading\Application\Port\OrderSubmissionQueueInterface;
use TradeManeuver\Trading\Domain\Order\ValueObject\OrderId;

/**
 * Queues the submission job on Laravel's PostgreSQL queue, which writes it on the connection of the use-case
 * transaction.
 */
final readonly class QueuedOrderSubmission implements OrderSubmissionQueueInterface
{
    public function __construct(private Dispatcher $dispatcher) {}

    public function enqueue(OrderId $orderId): void
    {
        $this->dispatcher->dispatch(new SubmitOrderJob($orderId->toString()));
    }
}
