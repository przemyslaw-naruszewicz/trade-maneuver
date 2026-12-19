<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Application\Order\Command\CancelOrder;

use Psr\Clock\ClockInterface;
use TradeManeuver\Trading\Application\Order\Exception\OrderCancellationRefusedException;
use TradeManeuver\Trading\Application\Order\Exception\UnknownOrderException;
use TradeManeuver\Trading\Application\Port\OrderCancellationRequestQueueInterface;
use TradeManeuver\Trading\Application\Port\SignalOutcomeRecordingQueueInterface;
use TradeManeuver\Trading\Domain\DomainEventRecorderInterface;
use TradeManeuver\Trading\Domain\Order\Exception\InvalidOrderValueException;
use TradeManeuver\Trading\Domain\Order\Exception\OrderNotCancellableException;
use TradeManeuver\Trading\Domain\Order\Exception\SignalValidityEndedException;
use TradeManeuver\Trading\Domain\Order\Repository\Exception\OrderChangedConcurrentlyException;
use TradeManeuver\Trading\Domain\Order\Repository\Exception\OrderDoesNotExistException;
use TradeManeuver\Trading\Domain\Order\Repository\OrderRepositoryInterface;
use TradeManeuver\Trading\Domain\Order\ValueObject\OrderId;
use TradeManeuver\Trading\Domain\TradeSignal\Repository\TradeSignalRepositoryInterface;

/**
 * Cancels an order in the command's transaction with the handlers of its domain events, which get the operator as the
 * actor. An approved order ends as cancelled, so the step that records the signal outcome is queued in a transaction of
 * its own. An open order becomes cancelling, and its cancellation request to the broker is queued, so it commits with
 * the cancellation and reaches the broker with no lock held.
 */
final readonly class CancelOrderCommandHandler
{
    public function __construct(
        private OrderRepositoryInterface $orders,
        private TradeSignalRepositoryInterface $tradeSignals,
        private DomainEventRecorderInterface $recorder,
        private SignalOutcomeRecordingQueueInterface $signalOutcomeRecordingQueue,
        private OrderCancellationRequestQueueInterface $cancellationRequestQueue,
        private ClockInterface $clock,
    ) {}

    /**
     * @throws OrderCancellationRefusedException when the order's status does not allow the cancellation, also when
     *                                           another operation changed the order first
     * @throws SignalValidityEndedException when the signal validity of the order has ended
     * @throws UnknownOrderException
     */
    public function handle(CancelOrderCommand $command): void
    {
        $orderId = self::orderIdOf($command->orderId);
        try {
            $order = $this->orders->get($orderId);
            $validUntil = $this->tradeSignals->get($order->tradeSignalId())->validUntil();
            $order->cancel($validUntil, $this->clock->now(), $this->recorder);
            $this->orders->save($order);
        } catch (OrderNotCancellableException|OrderChangedConcurrentlyException $notCancellable) {
            throw OrderCancellationRefusedException::forOrder($orderId, $notCancellable);
        } catch (OrderDoesNotExistException $missing) {
            throw UnknownOrderException::withId($command->orderId, $missing);
        }
        $cancellation = $order->cancellationToRequest();
        if ($cancellation === null) {
            $this->signalOutcomeRecordingQueue->enqueue($orderId);
        } else {
            $this->cancellationRequestQueue->enqueue($cancellation);
        }
    }

    /**
     * @throws UnknownOrderException when the identity is not an order identity
     */
    private static function orderIdOf(string $id): OrderId
    {
        try {
            return new OrderId($id);
        } catch (InvalidOrderValueException $invalid) {
            throw UnknownOrderException::withId($id, $invalid);
        }
    }
}
