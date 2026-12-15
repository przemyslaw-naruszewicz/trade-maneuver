<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Application\Order\Command\RecordOrderCancellation;

use Psr\Clock\ClockInterface;
use TradeManeuver\Trading\Application\Port\SignalOutcomeRecordingQueueInterface;
use TradeManeuver\Trading\Domain\DomainEventRecorderInterface;
use TradeManeuver\Trading\Domain\Order\Exception\InvalidOrderTransitionException;
use TradeManeuver\Trading\Domain\Order\Exception\InvalidOrderValueException;
use TradeManeuver\Trading\Domain\Order\Repository\Exception\OrderChangedConcurrentlyException;
use TradeManeuver\Trading\Domain\Order\Repository\Exception\OrderDoesNotExistException;
use TradeManeuver\Trading\Domain\Order\Repository\OrderRepositoryInterface;

/**
 * Records the cancellation that the broker confirms, in the command's transaction with the handlers of its domain
 * events. The confirmation ends the order, so it also queues the step that records the signal outcome in a transaction
 * of its own. A confirmation already recorded changes nothing and queues nothing.
 */
final readonly class RecordOrderCancellationCommandHandler
{
    public function __construct(
        private OrderRepositoryInterface $orders,
        private DomainEventRecorderInterface $recorder,
        private SignalOutcomeRecordingQueueInterface $signalOutcomeRecordingQueue,
        private ClockInterface $clock,
    ) {}

    /**
     * @throws InvalidOrderValueException when the executed quantity exceeds the order quantity
     * @throws InvalidOrderTransitionException when the order is not cancelling
     * @throws OrderChangedConcurrentlyException when the same confirmation was recorded at the same time; a retry finds it recorded
     * @throws OrderDoesNotExistException
     */
    public function handle(RecordOrderCancellationCommand $command): void
    {
        $orderId = $command->clientOrderId->orderId();
        $order = $this->orders->get($orderId);
        if (! $order->confirmCancellation($command->executedQuantity, $this->clock->now(), $this->recorder)) {
            return;
        }
        $this->orders->save($order);
        $this->signalOutcomeRecordingQueue->enqueue($orderId);
    }
}
