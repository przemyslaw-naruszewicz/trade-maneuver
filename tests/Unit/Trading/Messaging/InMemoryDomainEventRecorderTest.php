<?php

declare(strict_types=1);

namespace Tests\Unit\Trading\Messaging;

use LogicException;
use PHPUnit\Framework\TestCase;
use stdClass;
use TradeManeuver\Trading\Infrastructure\Messaging\InMemoryDomainEventRecorder;

final class InMemoryDomainEventRecorderTest extends TestCase
{
    public function test_an_event_recorded_while_no_command_runs_is_refused(): void
    {
        $recorder = new InMemoryDomainEventRecorder;

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('A stdClass domain event is refused: no command is running.');

        $recorder->record(new stdClass);
    }
}
