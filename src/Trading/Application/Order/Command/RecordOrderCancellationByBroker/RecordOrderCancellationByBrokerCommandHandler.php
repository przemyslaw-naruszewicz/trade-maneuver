<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Application\Order\Command\RecordOrderCancellationByBroker;

use Psr\Clock\ClockInterface;
use TradeManeuver\Trading\Application\Port\SignalOutcomeRecordingQueueInterface;
use TradeManeuver\Trading\Domain\DomainEventRecorderInterface;
use TradeManeuver\Trading\Domain\Order\Exception\InvalidOrderTransitionException;
use TradeManeuver\Trading\Domain\Order\Exception\InvalidOrderValueException;
use TradeManeuver\Trading\Domain\Order\Repository\Exception\OrderChangedConcurrentlyException;
use TradeManeuver\Trading\Domain\Order\Repository\Exception\OrderDoesNotExistException;
use TradeManeuver\Trading\Domain\Order\Repository\OrderRepositoryInterface;

/**
 * Records a cancellation that the broker made on its own, in the command's transaction with the handlers of its domain
 * events. The cancellation ends the order, so it also queues the step that records the signal outcome in a transaction
 * of its own. A report already recorded changes nothing and queues nothing.
 */
final readonly class RecordOrderCancellationByBrokerCommandHandler
{
    public function __construct(
        private OrderRepositoryInterface $orders,
        private DomainEventRecorderInterface $recorder,
        private SignalOutcomeRecordingQueueInterface $signalOutcomeRecordingQueue,
        private ClockInterface $clock,
    ) {}

    /**
     * @throws InvalidOrderValueException when the executed quantity exceeds the order quantity
     * @throws InvalidOrderTransitionException when the broker never held the order open
     * @throws OrderChangedConcurrentlyException when another operation changed the order at the same time; a retry decides on the result
     * @throws OrderDoesNotExistException
     */
    public function handle(RecordOrderCancellationByBrokerCommand $command): void
    {
        $orderId = $command->clientOrderId->orderId();
        $order = $this->orders->get($orderId);
        if (! $order->recordCancellationByBroker($command->executedQuantity, $this->clock->now(), $this->recorder)) {
            return;
        }
        $this->orders->save($order);
        $this->signalOutcomeRecordingQueue->enqueue($orderId);
    }
}
