<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Application\Workflow\OrderSubmission;

use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use TradeManeuver\Trading\Application\Order\Command\RecordOrderAcceptance\RecordOrderAcceptanceCommand;
use TradeManeuver\Trading\Application\Order\Command\RecordOrderRejection\RecordOrderRejectionCommand;
use TradeManeuver\Trading\Application\Order\Command\StartOrderSubmission\StartOrderSubmissionCommand;
use TradeManeuver\Trading\Application\Order\Query\OrderQueryInterface;
use TradeManeuver\Trading\Application\Port\BrokerGatewayInterface;
use TradeManeuver\Trading\Application\Port\CommandBusInterface;
use TradeManeuver\Trading\Application\Port\Exception\BrokerUnavailableException;
use TradeManeuver\Trading\Application\Port\TradingSessionCalendarInterface;
use TradeManeuver\Trading\Domain\Order\Repository\Exception\OrderChangedConcurrentlyException;
use TradeManeuver\Trading\Domain\Order\Repository\Exception\OrderDoesNotExistException;
use TradeManeuver\Trading\Domain\Order\ValueObject\OrderId;
use TradeManeuver\Trading\Domain\Order\ValueObject\OrderRejection;

/**
 * Submits an approved order to the broker during a regular trading session of its exchange, one command per step, each
 * in its own transaction: the first commits the submission intent, the broker is called between the steps with no lock
 * held, and the last records the acceptance or the broker's rejection, which ends the order.
 * Outside a session no command is sent, and the order stays approved: it waits until the scheduled time event "a
 * trading session opens" submits it.
 * The submission intent commits before the call, so a rerun after a failure or a crash finds the order no longer
 * approved and never submits it again. An uncertain result, such as a timeout, leaves the order submitting; resolving
 * it is a separate step.
 */
final readonly class OrderSubmissionOrchestrator
{
    public function __construct(
        private CommandBusInterface $commandBus,
        private BrokerGatewayInterface $brokerGateway,
        private OrderQueryInterface $orders,
        private TradingSessionCalendarInterface $tradingSessionCalendar,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {}

    /**
     * Submits the order if a trading session of its exchange is open.
     *
     * @throws OrderDoesNotExistException
     */
    public function submit(OrderId $orderId): void
    {
        $exchange = $this->orders->get($orderId)->exchange;
        $now = $this->clock->now();
        if (! $this->tradingSessionCalendar->isOpen($exchange, $now)) {
            $this->logger->info('No trading session of the exchange is open, so the order is not submitted until the next one opens.', [
                'orderId' => $orderId->toString(),
                'exchange' => $exchange->code(),
                'nextOpening' => $this->tradingSessionCalendar->nextOpening($exchange, $now)?->format(DATE_ATOM),
            ]);

            return;
        }
        $this->submitDuringTradingSession($orderId);
    }

    /**
     * The scheduled time event "a trading session opens": submits each approved order whose exchange has an open
     * trading session. It runs every minute, so the first run after a session opens submits the orders that wait for
     * it, also when the scheduler was not running at the opening time.
     */
    public function submitWaitingOrders(): void
    {
        $now = $this->clock->now();
        foreach ($this->orders->approved() as $order) {
            if ($this->tradingSessionCalendar->isOpen($order->exchange, $now)) {
                $this->submitUnlessStartedConcurrently($order->id);
            }
        }
    }

    private function submitUnlessStartedConcurrently(OrderId $orderId): void
    {
        try {
            $this->submitDuringTradingSession($orderId);
        } catch (OrderChangedConcurrentlyException) {
            // The order's queued submission started it at the same moment, or the operator cancelled it.
            $this->logger->info('The order changed at the same time, through another run starting its submission or the operator cancelling it, so this run leaves it.', ['orderId' => $orderId->toString()]);
        }
    }

    private function submitDuringTradingSession(OrderId $orderId): void
    {
        $submission = $this->commandBus->dispatch(new StartOrderSubmissionCommand($orderId));
        if ($submission === null) {
            $this->logger->info('The order is no longer approved, so it is not submitted again.', ['orderId' => $orderId->toString()]);

            return;
        }
        try {
            $result = $this->brokerGateway->submitOrder($submission);
        } catch (BrokerUnavailableException $uncertain) {
            $this->logger->error('The broker did not confirm the submission of an order, so its outcome is uncertain. The order stays submitting and is not submitted again.', [
                'orderId' => $orderId->toString(),
                'clientOrderId' => $submission->clientOrderId->toString(),
                'exception' => $uncertain,
            ]);

            return;
        }
        $this->commandBus->dispatch($result instanceof OrderRejection
            ? new RecordOrderRejectionCommand($orderId, $result)
            : new RecordOrderAcceptanceCommand($orderId, $result));
    }
}
