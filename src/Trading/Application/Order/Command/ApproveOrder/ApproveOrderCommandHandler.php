<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Application\Order\Command\ApproveOrder;

use Psr\Clock\ClockInterface;
use TradeManeuver\Trading\Application\Order\Exception\OrderAlreadyDecidedException;
use TradeManeuver\Trading\Application\Order\Exception\UnknownOrderException;
use TradeManeuver\Trading\Application\Port\OrderSubmissionQueueInterface;
use TradeManeuver\Trading\Domain\DomainEventRecorderInterface;
use TradeManeuver\Trading\Domain\Order\Exception\ApprovalLeavesZeroQuantityException;
use TradeManeuver\Trading\Domain\Order\Exception\InvalidOrderValueException;
use TradeManeuver\Trading\Domain\Order\Exception\OrderNotAwaitingApprovalException;
use TradeManeuver\Trading\Domain\Order\Exception\SignalValidityEndedException;
use TradeManeuver\Trading\Domain\Order\Repository\Exception\OrderChangedConcurrentlyException;
use TradeManeuver\Trading\Domain\Order\Repository\Exception\OrderDoesNotExistException;
use TradeManeuver\Trading\Domain\Order\Repository\OrderRepositoryInterface;
use TradeManeuver\Trading\Domain\Order\ValueObject\LimitPrice;
use TradeManeuver\Trading\Domain\Order\ValueObject\OrderId;
use TradeManeuver\Trading\Domain\TradeSignal\Repository\TradeSignalRepositoryInterface;

/**
 * Approves an order in the command's transaction with the handlers of its domain events and with the queued
 * submission of the order to the broker, which runs after the approval commits. The end of signal validity is a fact
 * of the order's trade signal, which the approval reads but does not change.
 */
final readonly class ApproveOrderCommandHandler
{
    public function __construct(
        private OrderRepositoryInterface $orders,
        private TradeSignalRepositoryInterface $tradeSignals,
        private DomainEventRecorderInterface $recorder,
        private OrderSubmissionQueueInterface $orderSubmissionQueue,
        private ClockInterface $clock,
    ) {}

    /**
     * @throws InvalidOrderValueException when the new limit price is not a valid limit price in the order currency
     * @throws ApprovalLeavesZeroQuantityException
     * @throws SignalValidityEndedException
     * @throws OrderAlreadyDecidedException when another decision on the order came first
     * @throws UnknownOrderException
     */
    public function handle(ApproveOrderCommand $command): void
    {
        $orderId = self::orderIdOf($command->orderId);
        $newLimitPriceAmount = $command->newLimitPriceAmount;

        try {
            $order = $this->orders->get($orderId);
            $newLimitPrice = $newLimitPriceAmount === null ? null : LimitPrice::of($newLimitPriceAmount, $order->limitPrice()->currencyCode());
            $validUntil = $this->tradeSignals->get($order->tradeSignalId())->validUntil();
            $order->approve($newLimitPrice, $validUntil, $this->clock->now(), $this->recorder);
            $this->orders->save($order);
            $this->orderSubmissionQueue->enqueue($orderId);
        } catch (OrderNotAwaitingApprovalException|OrderChangedConcurrentlyException $decidedFirst) {
            throw OrderAlreadyDecidedException::forOrder($orderId, $decidedFirst);
        } catch (OrderDoesNotExistException $missing) {
            throw UnknownOrderException::withId($command->orderId, $missing);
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
