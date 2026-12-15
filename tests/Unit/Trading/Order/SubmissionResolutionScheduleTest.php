<?php

declare(strict_types=1);

namespace Tests\Unit\Trading\Order;

use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TradeManeuver\Trading\Application\Workflow\SubmissionResolution\SubmissionResolutionBackoff;
use TradeManeuver\Trading\Application\Workflow\SubmissionResolution\SubmissionResolutionSchedule;
use TradeManeuver\Trading\Domain\Order\ValueObject\OrderId;

/**
 * When the step that resolves uncertain submissions queries an order: after the grace period, and after a failed
 * resolution only once a wait has passed that starts at the interval and doubles up to the maximum, ending half an
 * interval early.
 */
final class SubmissionResolutionScheduleTest extends TestCase
{
    private const string ORDER_ID = '019a5a6e-0000-7000-8000-0000000000c1';

    private const string FAILED_AT = '2026-11-09T11:02:00Z';

    public function test_an_order_is_queried_once_it_has_been_submitting_for_the_grace_period(): void
    {
        $schedule = new SubmissionResolutionSchedule(120, 60, 240);

        $this->assertEquals(new DateTimeImmutable('2026-11-09T11:00:00Z'), $schedule->submissionsStartedBy(new DateTimeImmutable(self::FAILED_AT)));
    }

    /**
     * @return iterable<string, array{int, int, int, string}>
     */
    public static function waits(): iterable
    {
        yield 'after the first failure, the interval' => [60, 240, 1, '2026-11-09T11:02:30Z'];
        yield 'after the second, twice the interval' => [60, 240, 2, '2026-11-09T11:03:30Z'];
        yield 'after the third, four times the interval' => [60, 240, 3, '2026-11-09T11:05:30Z'];
        yield 'after the fourth, the maximum' => [60, 240, 4, '2026-11-09T11:05:30Z'];
        yield 'a maximum between two doublings' => [60, 200, 3, '2026-11-09T11:04:50Z'];
        yield 'an odd interval ends a whole second early' => [5, 900, 2, '2026-11-09T11:02:08Z'];
        yield 'an interval of one second ends on time' => [1, 900, 3, '2026-11-09T11:02:04Z'];
    }

    #[DataProvider('waits')]
    public function test_the_wait_after_a_failed_resolution_doubles_up_to_the_maximum_and_ends_half_an_interval_early(int $interval, int $maxBackoff, int $failedResolutions, string $nextQueryAt): void
    {
        $schedule = new SubmissionResolutionSchedule(120, $interval, $maxBackoff);

        $this->assertEquals(new DateTimeImmutable($nextQueryAt), $schedule->nextQueryAfter($failedResolutions, new DateTimeImmutable(self::FAILED_AT)));
    }

    /**
     * @return iterable<string, array{int, int, int}>
     */
    public static function invalidDurations(): iterable
    {
        yield 'no grace period' => [0, 60, 240];
        yield 'no interval' => [120, 0, 240];
        yield 'a maximum wait shorter than the interval' => [120, 60, 59];
    }

    #[DataProvider('invalidDurations')]
    public function test_a_duration_the_step_cannot_keep_is_refused(int $gracePeriod, int $interval, int $maxBackoff): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(sprintf(
            'The grace period (%d s) and the interval (%d s) of the submission resolution must be positive, and its maximum backoff (%d s) at least the interval.',
            $gracePeriod,
            $interval,
            $maxBackoff,
        ));

        new SubmissionResolutionSchedule($gracePeriod, $interval, $maxBackoff);
    }

    public function test_the_shortest_durations_the_step_can_keep_are_accepted(): void
    {
        $schedule = new SubmissionResolutionSchedule(1, 1, 1);

        $this->assertEquals(new DateTimeImmutable('2026-11-09T11:02:01Z'), $schedule->nextQueryAfter(2, new DateTimeImmutable(self::FAILED_AT)));
    }

    public function test_a_backoff_counts_the_failed_resolutions_and_allows_the_next_query_from_its_time_on(): void
    {
        $schedule = new SubmissionResolutionSchedule(120, 60, 240);
        $orderId = new OrderId(self::ORDER_ID);

        $first = SubmissionResolutionBackoff::afterFailure($orderId, null, new DateTimeImmutable(self::FAILED_AT), $schedule);
        $second = SubmissionResolutionBackoff::afterFailure($orderId, $first, new DateTimeImmutable('2026-11-09T11:03:00Z'), $schedule);

        $this->assertSame([1, 2], [$first->failedResolutions, $second->failedResolutions]);
        $this->assertSame($orderId, $second->orderId);
        $this->assertEquals(new DateTimeImmutable('2026-11-09T11:04:30Z'), $second->nextQueryAt);
        $this->assertFalse($second->allowsQueryAt(new DateTimeImmutable('2026-11-09T11:04:29.999999Z')));
        $this->assertTrue($second->allowsQueryAt(new DateTimeImmutable('2026-11-09T11:04:30Z')));
    }
}
