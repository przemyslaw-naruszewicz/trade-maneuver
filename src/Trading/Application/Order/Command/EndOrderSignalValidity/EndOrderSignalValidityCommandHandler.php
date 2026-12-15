<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Application\Order\Command\EndOrderSignalValidity;

use Psr\Clock\ClockInterface;
use TradeManeuver\Trading\Application\Port\SignalOutcomeRecordingQueueInterface;
use TradeManeuver\Trading\Domain\DomainEventRecorderInterface;
use TradeManeuver\Trading\Domain\Order\Exception\SignalValidityNotEndedException;
use TradeManeuver\Trading\Domain\Order\Repository\Exception\OrderChangedConcurrentlyException;
use TradeManeuver\Trading\Domain\Order\Repository\Exception\OrderDoesNotExistException;
use TradeManeuver\Trading\Domain\Order\Repository\OrderRepositoryInterface;
use TradeManeuver\Trading\Domain\Order\ValueObject\ClientOrderId;
use TradeManeuver\Trading\Domain\TradeSignal\Repository\Exception\TradeSignalDoesNotExistException;
use TradeManeuver\Trading\Domain\TradeSignal\Repository\TradeSignalRepositoryInterface;

/**
 * Ends the signal validity of an order in the command's transaction with the handlers of its domain events. An order
 * not yet submitted lapses, which ends it, so the step that records the signal outcome is queued in a transaction of
 * its own. An open order becomes cancelling. The handler returns the client order identity of a cancelling order, also
 * of one an earlier run made cancelling, so that the broker receives its cancellation request again until it confirms
 * the cancellation.
 */
final readonly class EndOrderSignalValidityCommandHandler
{
    public function __construct(
        private OrderRepositoryInterface $orders,
        private TradeSignalRepositoryInterface $tradeSignals,
        private DomainEventRecorderInterface $recorder,
        private SignalOutcomeRecordingQueueInterface $signalOutcomeRecordingQueue,
        private ClockInterface $clock,
    ) {}

    /**
     * @throws SignalValidityNotEndedException when the signal validity of the order has not ended yet
     * @throws OrderChangedConcurrentlyException when another operation changed the order at the same time
     * @throws OrderDoesNotExistException
     * @throws TradeSignalDoesNotExistException
     */
    public function handle(EndOrderSignalValidityCommand $command): ?ClientOrderId
    {
        $order = $this->orders->get($command->orderId);
        $validUntil = $this->tradeSignals->get($order->tradeSignalId())->validUntil();
        if ($order->endSignalValidity($validUntil, $this->clock->now(), $this->recorder)) {
            $this->orders->save($order);
            if ($order->hasEnded()) {
                $this->signalOutcomeRecordingQueue->enqueue($command->orderId);
            }
        }

        return $order->cancellationToRequest();
    }
}
