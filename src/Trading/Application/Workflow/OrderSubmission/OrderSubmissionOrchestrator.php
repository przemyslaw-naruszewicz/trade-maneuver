<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Application\Workflow\OrderSubmission;

use TradeManeuver\Trading\Domain\Order\ValueObject\OrderId;

final readonly class OrderSubmissionOrchestrator
{
    public function submit(OrderId $orderId): void {}
}
