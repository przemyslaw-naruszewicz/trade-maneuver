<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Application\Order\Command\RecordOrderStatusAtBroker;

use Psr\Clock\ClockInterface;
use TradeManeuver\Trading\Application\Port\SignalOutcomeRecordingQueueInterface;
use TradeManeuver\Trading\Domain\DomainEventRecorderInterface;
use TradeManeuver\Trading\Domain\Order\Enum\OrderStatus;
use TradeManeuver\Trading\Domain\Order\Exception\InvalidOrderValueException;
use TradeManeuver\Trading\Domain\Order\Repository\Exception\OrderChangedConcurrentlyException;
use TradeManeuver\Trading\Domain\Order\Repository\Exception\OrderDoesNotExistException;
use TradeManeuver\Trading\Domain\Order\Repository\OrderRepositoryInterface;
use TradeManeuver\Trading\Domain\TradeSignal\Repository\Exception\TradeSignalDoesNotExistException;
use TradeManeuver\Trading\Domain\TradeSignal\Repository\TradeSignalRepositoryInterface;

/**
 * Records the broker's answer to the status query of a submitting order in the command's transaction with the handlers
 * of its domain events. An answer that ends the order also queues the step that records the signal outcome in a
 * transaction of its own. An order the broker does not know stays submitting while its signal validity lasts, and
 * lapses once it has ended. An order no longer submitting is left as it is.
 */
final readonly class RecordOrderStatusAtBrokerCommandHandler
{
    public function __construct(
        private OrderRepositoryInterface $orders,
        private TradeSignalRepositoryInterface $tradeSignals,
        private DomainEventRecorderInterface $recorder,
        private SignalOutcomeRecordingQueueInterface $signalOutcomeRecordingQueue,
        private ClockInterface $clock,
    ) {}

    /**
     * @return bool whether the order is resolved, that is, no longer submitting
     *
     * @throws InvalidOrderValueException when the answer contradicts the order's quantity
     * @throws OrderChangedConcurrentlyException when another operation changed the order at the same time
     * @throws OrderDoesNotExistException
     * @throws TradeSignalDoesNotExistException
     */
    public function handle(RecordOrderStatusAtBrokerCommand $command): bool
    {
        $order = $this->orders->get($command->orderId);
        $validUntil = $this->tradeSignals->get($order->tradeSignalId())->validUntil();
        if ($order->resolveSubmission($command->statusAtBroker, $validUntil, $this->clock->now(), $this->recorder)) {
            $this->orders->save($order);
            if ($order->hasEnded()) {
                $this->signalOutcomeRecordingQueue->enqueue($command->orderId);
            }
        }

        return $order->status() !== OrderStatus::Submitting;
    }
}
