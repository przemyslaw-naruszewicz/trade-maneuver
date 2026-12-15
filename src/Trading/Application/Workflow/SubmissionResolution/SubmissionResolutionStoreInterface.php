<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Application\Workflow\SubmissionResolution;

use TradeManeuver\Trading\Domain\Order\ValueObject\OrderId;

/**
 * Keeps the backoff of each order whose uncertain submission is being resolved. A failed resolution changes no
 * aggregate, so the backoff commits on its own.
 */
interface SubmissionResolutionStoreInterface
{
    /**
     * The backoff of the order, or null when no resolution of it has failed.
     */
    public function backoffOf(OrderId $orderId): ?SubmissionResolutionBackoff;

    public function save(SubmissionResolutionBackoff $backoff): void;
}
