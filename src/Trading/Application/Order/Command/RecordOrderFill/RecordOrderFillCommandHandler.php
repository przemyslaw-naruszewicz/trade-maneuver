<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Application\Order\Command\RecordOrderFill;

use Psr\Clock\ClockInterface;
use TradeManeuver\Trading\Application\Port\SignalOutcomeRecordingQueueInterface;
use TradeManeuver\Trading\Domain\DomainEventRecorderInterface;
use TradeManeuver\Trading\Domain\Order\Exception\InvalidOrderTransitionException;
use TradeManeuver\Trading\Domain\Order\Exception\InvalidOrderValueException;
use TradeManeuver\Trading\Domain\Order\Exception\PartialFillNotSupportedException;
use TradeManeuver\Trading\Domain\Order\Repository\Exception\OrderChangedConcurrentlyException;
use TradeManeuver\Trading\Domain\Order\Repository\Exception\OrderDoesNotExistException;
use TradeManeuver\Trading\Domain\Order\Repository\OrderRepositoryInterface;

/**
 * Records a fill that the broker reports, in the command's transaction with the handlers of its domain events. Only a
 * fill of the entire quantity is recorded, which ends the order, so it also queues the step that records the signal
 * outcome in a transaction of its own. A fill already recorded changes nothing and queues nothing, so a repeated report
 * does not count twice.
 */
final readonly class RecordOrderFillCommandHandler
{
    public function __construct(
        private OrderRepositoryInterface $orders,
        private DomainEventRecorderInterface $recorder,
        private SignalOutcomeRecordingQueueInterface $signalOutcomeRecordingQueue,
        private ClockInterface $clock,
    ) {}

    /**
     * @throws InvalidOrderValueException when the executed quantity exceeds the order quantity
     * @throws InvalidOrderTransitionException when the order is not open
     * @throws PartialFillNotSupportedException
     * @throws OrderChangedConcurrentlyException when the same fill was recorded at the same time; a retry finds it recorded
     * @throws OrderDoesNotExistException
     */
    public function handle(RecordOrderFillCommand $command): void
    {
        $orderId = $command->clientOrderId->orderId();
        $order = $this->orders->get($orderId);
        if (! $order->recordFill($command->executedQuantity, $this->clock->now(), $this->recorder)) {
            return;
        }
        $this->orders->save($order);
        $this->signalOutcomeRecordingQueue->enqueue($orderId);
    }
}
