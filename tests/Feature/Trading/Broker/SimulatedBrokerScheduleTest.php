<?php

declare(strict_types=1);

namespace Tests\Feature\Trading\Broker;

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The scheduler runs the simulated broker's step at the configured interval.
 */
final class SimulatedBrokerScheduleTest extends TestCase
{
    public function test_the_scheduler_runs_the_step_every_five_seconds_by_default(): void
    {
        $this->assertSame(5, $this->scheduledStep()?->repeatSeconds);
    }

    /**
     * @return iterable<string, array{int, int|null, string}>
     */
    public static function intervals(): iterable
    {
        foreach ([1, 2, 5, 10, 15, 20, 30] as $seconds) {
            yield sprintf('every %d seconds', $seconds) => [$seconds, $seconds, '* * * * *'];
        }
        yield 'every minute' => [60, null, '* * * * *'];
    }

    #[DataProvider('intervals')]
    public function test_the_interval_of_the_step_is_configurable(int $seconds, ?int $repeatSeconds, string $expression): void
    {
        config(['trading.simulated_broker.step_interval_seconds' => $seconds]);

        $step = $this->scheduledStep();

        $this->assertNotNull($step);
        $this->assertSame($repeatSeconds, $step->repeatSeconds);
        $this->assertSame($expression, $step->expression);
    }

    public function test_an_interval_the_scheduler_cannot_run_is_refused(): void
    {
        config(['trading.simulated_broker.step_interval_seconds' => 7]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('trading.simulated_broker.step_interval_seconds must be one of 1, 2, 5, 10, 15, 20, 30, or 60, and it is 7.');

        $this->scheduledStep();
    }

    private function scheduledStep(): ?Event
    {
        $this->app->forgetInstance(Schedule::class);
        foreach ($this->app->make(Schedule::class)->events() as $event) {
            if ($event->description === 'trading:simulated-broker-step') {
                return $event;
            }
        }

        return null;
    }
}
