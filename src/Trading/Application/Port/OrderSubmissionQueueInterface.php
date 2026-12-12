<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Application\Port;

use TradeManeuver\Trading\Domain\Order\ValueObject\OrderId;

/**
 * Queues the submission of an approved order durably in the caller's transaction, so it commits with the approval and
 * still runs after a crash or restart. A submission may run more than once.
 */
interface OrderSubmissionQueueInterface
{
    public function enqueue(OrderId $orderId): void;
}
