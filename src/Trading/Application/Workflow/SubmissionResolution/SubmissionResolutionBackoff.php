<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Application\Workflow\SubmissionResolution;

use DateTimeImmutable;
use TradeManeuver\Trading\Domain\Order\ValueObject\OrderId;

/**
 * How many resolutions of an uncertain submission failed so far, because the broker did not know the order or did not
 * answer, and when the order's status may be queried next. An order whose resolution has not failed has none.
 */
final readonly class SubmissionResolutionBackoff
{
    private function __construct(
        public OrderId $orderId,
        public int $failedResolutions,
        public DateTimeImmutable $nextQueryAt,
    ) {}

    public static function of(OrderId $orderId, int $failedResolutions, DateTimeImmutable $nextQueryAt): self
    {
        return new self($orderId, $failedResolutions, $nextQueryAt);
    }

    /**
     * The backoff after one more resolution of the order failed at the time, counting from the previous backoff, or
     * from none after the first failure.
     */
    public static function afterFailure(OrderId $orderId, ?self $previous, DateTimeImmutable $failedAt, SubmissionResolutionSchedule $schedule): self
    {
        $failedResolutions = ($previous->failedResolutions ?? 0) + 1;

        return new self($orderId, $failedResolutions, $schedule->nextQueryAfter($failedResolutions, $failedAt));
    }

    public function allowsQueryAt(DateTimeImmutable $at): bool
    {
        return $at >= $this->nextQueryAt;
    }
}
