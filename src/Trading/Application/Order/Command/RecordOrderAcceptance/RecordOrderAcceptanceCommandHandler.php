<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Application\Order\Command\RecordOrderAcceptance;

use Psr\Clock\ClockInterface;
use TradeManeuver\Trading\Domain\DomainEventRecorderInterface;
use TradeManeuver\Trading\Domain\Order\Exception\InvalidOrderTransitionException;
use TradeManeuver\Trading\Domain\Order\Repository\Exception\OrderChangedConcurrentlyException;
use TradeManeuver\Trading\Domain\Order\Repository\Exception\OrderDoesNotExistException;
use TradeManeuver\Trading\Domain\Order\Repository\OrderRepositoryInterface;

/**
 * Makes a submitting order open under the broker order identity, in the command's transaction with the handlers of
 * its domain events.
 */
final readonly class RecordOrderAcceptanceCommandHandler
{
    public function __construct(
        private OrderRepositoryInterface $orders,
        private DomainEventRecorderInterface $recorder,
        private ClockInterface $clock,
    ) {}

    /**
     * @throws InvalidOrderTransitionException when the order is not submitting
     * @throws OrderChangedConcurrentlyException
     * @throws OrderDoesNotExistException
     */
    public function handle(RecordOrderAcceptanceCommand $command): void
    {
        $order = $this->orders->get($command->orderId);
        $order->accept($command->brokerOrderId, $this->clock->now(), $this->recorder);
        $this->orders->save($order);
    }
}
