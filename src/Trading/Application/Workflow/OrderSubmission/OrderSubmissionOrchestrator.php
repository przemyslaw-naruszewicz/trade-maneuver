<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Application\Workflow\OrderSubmission;

use Psr\Log\LoggerInterface;
use TradeManeuver\Trading\Application\Order\Command\RecordOrderAcceptance\RecordOrderAcceptanceCommand;
use TradeManeuver\Trading\Application\Order\Command\RecordOrderRejection\RecordOrderRejectionCommand;
use TradeManeuver\Trading\Application\Order\Command\StartOrderSubmission\StartOrderSubmissionCommand;
use TradeManeuver\Trading\Application\Port\BrokerGatewayInterface;
use TradeManeuver\Trading\Application\Port\CommandBusInterface;
use TradeManeuver\Trading\Application\Port\Exception\BrokerUnavailableException;
use TradeManeuver\Trading\Domain\Order\ValueObject\OrderId;
use TradeManeuver\Trading\Domain\Order\ValueObject\OrderRejection;

/**
 * Submits an approved order to the broker, one command per step, each in its own transaction: the first commits the
 * submission intent, the broker is called between the steps with no lock held, and the last records the acceptance or
 * the broker's rejection, which ends the order.
 * The submission intent commits before the call, so a rerun after a failure or a crash finds the order no longer
 * approved and never submits it again. An uncertain result, such as a timeout, leaves the order submitting; resolving
 * it is a separate step.
 */
final readonly class OrderSubmissionOrchestrator
{
    public function __construct(
        private CommandBusInterface $commandBus,
        private BrokerGatewayInterface $brokerGateway,
        private LoggerInterface $logger,
    ) {}

    public function submit(OrderId $orderId): void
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
