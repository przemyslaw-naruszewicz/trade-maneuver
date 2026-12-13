<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Application\Order\Command\RecordOrderRejection;

use Psr\Clock\ClockInterface;
use TradeManeuver\Trading\Application\Port\SignalOutcomeRecordingQueueInterface;
use TradeManeuver\Trading\Domain\DomainEventRecorderInterface;
use TradeManeuver\Trading\Domain\Order\Exception\InvalidOrderTransitionException;
use TradeManeuver\Trading\Domain\Order\Repository\Exception\OrderChangedConcurrentlyException;
use TradeManeuver\Trading\Domain\Order\Repository\Exception\OrderDoesNotExistException;
use TradeManeuver\Trading\Domain\Order\Repository\OrderRepositoryInterface;

/**
 * Ends a submitting order as rejected, in the command's transaction with the handlers of its domain events, and queues
 * the step that records the signal outcome in a transaction of its own.
 */
final readonly class RecordOrderRejectionCommandHandler
{
    public function __construct(
        private OrderRepositoryInterface $orders,
        private DomainEventRecorderInterface $recorder,
        private SignalOutcomeRecordingQueueInterface $signalOutcomeRecordingQueue,
        private ClockInterface $clock,
    ) {}

    /**
     * @throws InvalidOrderTransitionException when the order is not submitting
     * @throws OrderChangedConcurrentlyException
     * @throws OrderDoesNotExistException
     */
    public function handle(RecordOrderRejectionCommand $command): void
    {
        $order = $this->orders->get($command->orderId);
        $order->reject($command->rejection, $this->clock->now(), $this->recorder);
        $this->orders->save($order);
        $this->signalOutcomeRecordingQueue->enqueue($command->orderId);
    }
}
