<?php

declare(strict_types=1);

namespace Tests\Feature\Trading\Order;

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * The scheduler runs the step that resolves uncertain submissions at the configured interval, one run at a time.
 */
final class SubmissionResolutionScheduledStepTest extends TestCase
{
    public function test_the_scheduler_runs_the_step_every_thirty_seconds_by_default_and_skips_a_run_while_one_is_running(): void
    {
        $step = $this->scheduledStep();

        $this->assertNotNull($step);
        $this->assertSame(30, $step->repeatSeconds);
        $this->assertTrue($step->withoutOverlapping);
    }

    public function test_the_interval_of_the_step_is_configurable(): void
    {
        config(['trading.submission_resolution.interval_seconds' => 10]);

        $this->assertSame(10, $this->scheduledStep()?->repeatSeconds);
    }

    public function test_an_interval_the_scheduler_cannot_run_is_refused(): void
    {
        config(['trading.submission_resolution.interval_seconds' => 7]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('trading.submission_resolution.interval_seconds must be one of 1, 2, 5, 10, 15, 20, 30, or 60, and it is 7.');

        $this->scheduledStep();
    }

    private function scheduledStep(): ?Event
    {
        $this->app->forgetInstance(Schedule::class);
        foreach ($this->app->make(Schedule::class)->events() as $event) {
            if ($event->description === 'trading:uncertain-submission-resolution') {
                return $event;
            }
        }

        return null;
    }
}
