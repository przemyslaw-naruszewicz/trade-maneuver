<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Application\Order\Command\StartOrderSubmission;

use Psr\Clock\ClockInterface;
use TradeManeuver\Trading\Domain\DomainEventRecorderInterface;
use TradeManeuver\Trading\Domain\Order\Exception\InvalidOrderTransitionException;
use TradeManeuver\Trading\Domain\Order\Repository\Exception\OrderChangedConcurrentlyException;
use TradeManeuver\Trading\Domain\Order\Repository\Exception\OrderDoesNotExistException;
use TradeManeuver\Trading\Domain\Order\Repository\OrderRepositoryInterface;
use TradeManeuver\Trading\Domain\Order\ValueObject\OrderSubmission;

/**
 * Makes an approved order submitting in the command's transaction with the handlers of its domain events, and returns
 * what the broker receives. An order that is no longer approved, because an earlier run already started its
 * submission, returns nothing, so it is never submitted a second time.
 */
final readonly class StartOrderSubmissionCommandHandler
{
    public function __construct(
        private OrderRepositoryInterface $orders,
        private DomainEventRecorderInterface $recorder,
        private ClockInterface $clock,
    ) {}

    /**
     * @throws OrderChangedConcurrentlyException when another run started the submission at the same time
     * @throws OrderDoesNotExistException
     */
    public function handle(StartOrderSubmissionCommand $command): ?OrderSubmission
    {
        $order = $this->orders->get($command->orderId);
        try {
            // The order refuses the transition before it records anything.
            $submission = $order->startSubmission($this->clock->now(), $this->recorder);
        } catch (InvalidOrderTransitionException) {
            return null;
        }
        $this->orders->save($order);

        return $submission;
    }
}
