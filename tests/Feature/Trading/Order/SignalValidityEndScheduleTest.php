<?php

declare(strict_types=1);

namespace Tests\Feature\Trading\Order;

use Illuminate\Console\Scheduling\Schedule;
use Tests\TestCase;

/**
 * The scheduler raises the time event "signal validity ends" every minute, before the time event "a trading session
 * opens", so that an order whose signal validity ended lapses before a run of the same minute could submit it.
 * SignalValidityEndTest runs the event.
 */
final class SignalValidityEndScheduleTest extends TestCase
{
    public function test_the_scheduler_raises_the_time_event_every_minute_without_overlapping_runs_before_the_trading_session_opening(): void
    {
        $this->app->forgetInstance(Schedule::class);
        $events = [];
        foreach ($this->app->make(Schedule::class)->events() as $position => $event) {
            $events[(string) $event->description] = ['position' => $position, 'event' => $event];
        }

        $this->assertArrayHasKey('trading:signal-validity-ends', $events, 'The time event "signal validity ends" was expected in the schedule.');
        $event = $events['trading:signal-validity-ends']['event'];
        $this->assertSame('* * * * *', $event->expression);
        $this->assertNull($event->repeatSeconds);
        $this->assertTrue($event->withoutOverlapping);
        $this->assertLessThan($events['trading:trading-session-opens']['position'], $events['trading:signal-validity-ends']['position']);
    }
}
