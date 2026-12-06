<?php

declare(strict_types=1);

namespace Tests\Unit\Trading\Messaging;

use LogicException;
use PHPUnit\Framework\TestCase;
use stdClass;
use TradeManeuver\Trading\Application\Order\Command\ApproveOrder\ApproveOrderCommand;
use TradeManeuver\Trading\Application\Order\Command\RefuseOrder\RefuseOrderCommand;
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

    public function test_the_open_frame_holds_the_events_of_the_running_command_in_the_order_of_recording(): void
    {
        $recorder = new InMemoryDomainEventRecorder;
        $first = new stdClass;
        $second = new stdClass;

        $recorder->openFrame(ApproveOrderCommand::class);
        $recorder->record($first);
        $recorder->record($second);

        $this->assertSame([$first, $second], $recorder->frameEvents());
    }

    public function test_a_frame_is_refused_while_the_frame_of_another_command_is_open(): void
    {
        $recorder = new InMemoryDomainEventRecorder;
        $recorder->openFrame(ApproveOrderCommand::class);
        $event = new stdClass;
        $recorder->record($event);

        try {
            $recorder->openFrame(RefuseOrderCommand::class);
            $this->fail('The second frame was expected to be refused.');
        } catch (LogicException $refusal) {
            $this->assertSame(RefuseOrderCommand::class.' is refused: another command is still running, '.ApproveOrderCommand::class.'.', $refusal->getMessage());
        }

        $this->assertSame([$event], $recorder->frameEvents());
    }

    public function test_closing_the_frame_discards_its_events_and_ends_the_command(): void
    {
        $recorder = new InMemoryDomainEventRecorder;
        $recorder->openFrame(ApproveOrderCommand::class);
        $recorder->record(new stdClass);

        $recorder->closeFrame();

        $this->assertSame([], $recorder->frameEvents());
        $this->expectException(LogicException::class);
        $recorder->record(new stdClass);
    }

    public function test_the_next_frame_starts_empty(): void
    {
        $recorder = new InMemoryDomainEventRecorder;
        $recorder->openFrame(ApproveOrderCommand::class);
        $recorder->record(new stdClass);
        $recorder->closeFrame();

        $recorder->openFrame(RefuseOrderCommand::class);

        $this->assertSame([], $recorder->frameEvents());
    }
}
