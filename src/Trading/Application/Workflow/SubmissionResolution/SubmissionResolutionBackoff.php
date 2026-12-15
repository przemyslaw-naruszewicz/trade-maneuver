<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Application\Workflow\SubmissionResolution;

use DateTimeImmutable;
use TradeManeuver\Trading\Domain\Order\ValueObject\OrderId;

/**
 * How many resolutions of an uncertain submission failed so far, because the broker did not know the order or did not
 * answer, and when the order's status may be queried next.
 */
final readonly class SubmissionResolutionBackoff
{
    private function __construct(
        public OrderId $orderId,
        public int $failedResolutions,
        public ?DateTimeImmutable $nextQueryAt,
    ) {}

    /**
     * An order whose resolution has not failed yet, so its status may be queried at once.
     */
    public static function none(OrderId $orderId): self
    {
        return new self($orderId, 0, null);
    }

    public static function of(OrderId $orderId, int $failedResolutions, DateTimeImmutable $nextQueryAt): self
    {
        return new self($orderId, $failedResolutions, $nextQueryAt);
    }

    public function allowsQueryAt(DateTimeImmutable $at): bool
    {
        return $this->nextQueryAt === null || $at >= $this->nextQueryAt;
    }

    /**
     * The backoff after one more resolution failed at the time.
     */
    public function afterFailureAt(DateTimeImmutable $failedAt, SubmissionResolutionSchedule $schedule): self
    {
        $failedResolutions = $this->failedResolutions + 1;

        return new self($this->orderId, $failedResolutions, $schedule->nextQueryAfter($failedResolutions, $failedAt));
    }
}
