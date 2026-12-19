<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Infrastructure\Messaging\Jobs;

use Illuminate\Contracts\Bus\Dispatcher;
use TradeManeuver\Trading\Application\Port\OrderCancellationRequestQueueInterface;
use TradeManeuver\Trading\Domain\Order\ValueObject\ClientOrderId;

/**
 * Queues the cancellation request job on Laravel's PostgreSQL queue, which writes it on the connection of the use-case
 * transaction.
 */
final readonly class QueuedOrderCancellationRequest implements OrderCancellationRequestQueueInterface
{
    public function __construct(private Dispatcher $dispatcher) {}

    public function enqueue(ClientOrderId $clientOrderId): void
    {
        $this->dispatcher->dispatch(new RequestOrderCancellationJob($clientOrderId->toString()));
    }
}
