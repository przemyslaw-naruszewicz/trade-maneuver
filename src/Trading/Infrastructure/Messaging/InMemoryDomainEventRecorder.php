<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Infrastructure\Messaging;

use LogicException;
use TradeManeuver\Trading\Domain\DomainEventRecorderInterface;

/**
 * Keeps the domain events of the running command in a frame that the command bus's middleware opens and closes. One
 * instance serves the whole process, so the handlers record into the frame of the command they run in, and an event
 * recorded while no command runs is refused.
 */
final class InMemoryDomainEventRecorder implements DomainEventRecorderInterface
{
    /** The command whose frame is open, or null while no command runs. */
    private ?string $command = null;

    /** @var list<object> */
    private array $events = [];

    /**
     * @throws LogicException when an event is recorded while no command runs
     */
    public function record(object $event): void
    {
        if ($this->command === null) {
            throw new LogicException(sprintf('A %s domain event is refused: no command is running.', $event::class));
        }
        $this->events[] = $event;
    }

    /**
     * Opens the empty frame of a command.
     *
     * @param  class-string  $command
     *
     * @throws LogicException when the frame of another command is open
     */
    public function openFrame(string $command): void
    {
        if ($this->command !== null) {
            throw new LogicException(sprintf('%s is refused: another command is still running, %s.', $command, $this->command));
        }
        $this->command = $command;
    }

    /**
     * The events recorded in the open frame, in the order of recording.
     *
     * @return list<object>
     */
    public function frameEvents(): array
    {
        return $this->events;
    }

    /**
     * Closes the open frame and discards its events.
     */
    public function closeFrame(): void
    {
        $this->command = null;
        $this->events = [];
    }
}
