<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Application\Workflow\SignalValidityEnd;

use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use TradeManeuver\Trading\Application\Order\Command\EndOrderSignalValidity\EndOrderSignalValidityCommand;
use TradeManeuver\Trading\Application\Order\Query\OrderQueryInterface;
use TradeManeuver\Trading\Application\Port\BrokerGatewayInterface;
use TradeManeuver\Trading\Application\Port\CommandBusInterface;
use TradeManeuver\Trading\Application\Port\Exception\BrokerUnavailableException;
use TradeManeuver\Trading\Domain\Order\Repository\Exception\OrderChangedConcurrentlyException;
use TradeManeuver\Trading\Domain\Order\ValueObject\ClientOrderId;
use TradeManeuver\Trading\Domain\Order\ValueObject\OrderId;

/**
 * The scheduled time event "signal validity ends". It runs every minute and ends the signal validity of each order
 * whose trade signal's validity has ended, one command per order, each in its own transaction: an order not yet
 * submitted lapses, and an open order becomes cancelling. The broker then receives the cancellation request with no
 * lock held. A cancelling order's request is sent again on every run until the broker confirms the cancellation, so a
 * request the broker did not confirm, such as one that timed out, is retried; a repeated request changes nothing at the
 * broker. Each run also requests again the cancellation of every order the operator cancelled whose signal validity
 * lasts, until the broker confirms it.
 */
final readonly class SignalValidityEndOrchestrator
{
    public function __construct(
        private CommandBusInterface $commandBus,
        private BrokerGatewayInterface $brokerGateway,
        private OrderQueryInterface $orders,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {}

    public function endSignalValidityOfOrders(): void
    {
        $now = $this->clock->now();
        foreach ($this->orders->withSignalValidityEndedAt($now) as $orderId) {
            $this->endSignalValidityOf($orderId);
        }
        foreach ($this->orders->cancellingWithSignalValidityLastingAt($now) as $orderId) {
            $this->requestCancellation(ClientOrderId::of($orderId));
        }
    }

    private function endSignalValidityOf(OrderId $orderId): void
    {
        try {
            $cancellation = $this->commandBus->dispatch(new EndOrderSignalValidityCommand($orderId));
        } catch (OrderChangedConcurrentlyException) {
            // A decision, a fill, or another run changed the order at the same moment; the next run sees the result.
            $this->logger->info('Another operation changed the order at the same time, so the next run of the time event "signal validity ends" handles it.', ['orderId' => $orderId->toString()]);

            return;
        }
        if ($cancellation !== null) {
            $this->requestCancellation($cancellation);
        }
    }

    /**
     * Requests the cancellation of a cancelling order at the broker. A request the broker does not confirm leaves the
     * order cancelling, and a later run requests its cancellation again.
     */
    public function requestCancellation(ClientOrderId $cancellation): void
    {
        try {
            $this->brokerGateway->cancelOrder($cancellation);
        } catch (BrokerUnavailableException $unconfirmed) {
            $this->logger->error('The broker did not confirm the request to cancel an order. The order stays cancelling, and the next run of the time event "signal validity ends" requests its cancellation again.', [
                'orderId' => $cancellation->orderId()->toString(),
                'clientOrderId' => $cancellation->toString(),
                'exception' => $unconfirmed,
            ]);
        }
    }
}
