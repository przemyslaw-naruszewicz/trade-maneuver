<?php

declare(strict_types=1);

namespace Tests\Feature\Trading\Order;

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Tests\TestCase;

/**
 * The scheduler raises the time event "a trading session opens" every minute. OrderSubmissionTest runs the event.
 */
final class TradingSessionOpeningScheduleTest extends TestCase
{
    public function test_the_scheduler_raises_the_time_event_every_minute_without_overlapping_runs(): void
    {
        $event = $this->scheduledEvent();

        $this->assertNotNull($event, 'The time event "a trading session opens" was expected in the schedule.');
        $this->assertSame('* * * * *', $event->expression);
        $this->assertNull($event->repeatSeconds);
        $this->assertTrue($event->withoutOverlapping);
    }

    private function scheduledEvent(): ?Event
    {
        $this->app->forgetInstance(Schedule::class);
        foreach ($this->app->make(Schedule::class)->events() as $event) {
            if ($event->description === 'trading:trading-session-opens') {
                return $event;
            }
        }

        return null;
    }
}
