<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Application\Port;

use TradeManeuver\Trading\Domain\Order\ValueObject\ClientOrderId;

/**
 * Queues the request to cancel a cancelling order at the broker durably in the caller's transaction, so it commits with
 * the cancellation and still runs after a crash or restart. A request may run more than once; a repeated request
 * changes nothing at the broker.
 */
interface OrderCancellationRequestQueueInterface
{
    public function enqueue(ClientOrderId $clientOrderId): void;
}
