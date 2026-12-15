<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Application\Workflow\SubmissionResolution;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * When the scheduled step queries the status of a submitting order: once the order has been submitting for the grace
 * period, which exceeds the time a submission may take, and after a failed resolution only once the wait has passed.
 * The wait starts at the step's interval and doubles after each failed resolution, up to the maximum.
 */
final readonly class SubmissionResolutionSchedule
{
    /**
     * @throws InvalidArgumentException when a duration is not positive or the maximum wait is shorter than the interval
     */
    public function __construct(
        private int $gracePeriodSeconds,
        private int $intervalSeconds,
        private int $maxBackoffSeconds,
    ) {
        if ($gracePeriodSeconds < 1 || $intervalSeconds < 1 || $maxBackoffSeconds < $intervalSeconds) {
            throw new InvalidArgumentException(sprintf(
                'The grace period (%d s) and the interval (%d s) of the submission resolution must be positive, and its maximum backoff (%d s) at least the interval.',
                $gracePeriodSeconds,
                $intervalSeconds,
                $maxBackoffSeconds,
            ));
        }
    }

    /**
     * The latest submission start of an order that the step queries at the time.
     */
    public function submissionsStartedBy(DateTimeImmutable $at): DateTimeImmutable
    {
        return $at->modify(sprintf('-%d seconds', $this->gracePeriodSeconds));
    }

    /**
     * When the order may be queried again after its failed resolution at the time. The wait ends half an interval
     * early, so the run due at its end queries the order also when that run reads the clock a little earlier than the
     * run before it did.
     */
    public function nextQueryAfter(int $failedResolutions, DateTimeImmutable $failedAt): DateTimeImmutable
    {
        $backoffSeconds = $this->intervalSeconds;
        for ($failure = 1; $failure < $failedResolutions && $backoffSeconds < $this->maxBackoffSeconds; $failure++) {
            $backoffSeconds *= 2;
        }
        $backoffMicroseconds = 1_000_000 * min($backoffSeconds, $this->maxBackoffSeconds) - 500_000 * $this->intervalSeconds;

        return $failedAt->modify(sprintf('+%d microseconds', $backoffMicroseconds));
    }
}
