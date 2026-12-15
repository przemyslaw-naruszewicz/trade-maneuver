<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Application\Workflow\SubmissionResolution;

use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Throwable;
use TradeManeuver\Trading\Application\Order\Command\RecordOrderStatusAtBroker\RecordOrderStatusAtBrokerCommand;
use TradeManeuver\Trading\Application\Order\Query\Dto\OrderDto;
use TradeManeuver\Trading\Application\Order\Query\OrderQueryInterface;
use TradeManeuver\Trading\Application\Port\BrokerGatewayInterface;
use TradeManeuver\Trading\Application\Port\CommandBusInterface;
use TradeManeuver\Trading\Application\Port\Exception\BrokerUnavailableException;
use TradeManeuver\Trading\Domain\Order\Exception\InvalidOrderValueException;
use TradeManeuver\Trading\Domain\Order\Repository\Exception\OrderChangedConcurrentlyException;
use TradeManeuver\Trading\Domain\Order\ValueObject\ClientOrderId;

/**
 * The scheduled step that resolves uncertain submissions, whatever left the order submitting: a submission timeout, a
 * connection failure after the request was sent, or a crash after the submission intent was committed. For each order
 * submitting for longer than the grace period whose backoff allows another query, it asks the broker for the order's
 * status by its client order identity with no lock held, then sends one command that records the answer in its own
 * transaction. It never submits an order again. When the broker does not know the order or does not answer, the order
 * stays submitting, and its status is queried again after a wait that grows with each failed resolution; so does an
 * order whose answer contradicts it, which does not keep the step from resolving the orders after it.
 */
final readonly class SubmissionResolutionOrchestrator
{
    public function __construct(
        private CommandBusInterface $commandBus,
        private BrokerGatewayInterface $brokerGateway,
        private OrderQueryInterface $orders,
        private SubmissionResolutionStoreInterface $store,
        private SubmissionResolutionSchedule $schedule,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {}

    public function resolveUncertainSubmissions(): void
    {
        $now = $this->clock->now();
        foreach ($this->orders->submittingSince($this->schedule->submissionsStartedBy($now)) as $order) {
            $backoff = $this->store->backoffOf($order->id);
            if ($backoff === null || $backoff->allowsQueryAt($now)) {
                $this->resolve($order, $backoff, $now);
            }
        }
    }

    private function resolve(OrderDto $order, ?SubmissionResolutionBackoff $backoff, DateTimeImmutable $now): void
    {
        $clientOrderId = ClientOrderId::of($order->id);
        try {
            $statusAtBroker = $this->brokerGateway->queryOrderStatus($clientOrderId);
        } catch (BrokerUnavailableException $unanswered) {
            $this->recordFailedResolution(
                'The broker did not answer the status query of an order whose submission is uncertain. The order stays submitting, and its status is queried again later.',
                $order,
                $backoff,
                $now,
                $unanswered,
            );

            return;
        }
        try {
            $resolved = $this->commandBus->dispatch(new RecordOrderStatusAtBrokerCommand($order->id, $statusAtBroker));
        } catch (InvalidOrderValueException $contradiction) {
            $this->recordFailedResolution(
                'The broker\'s answer to the status query contradicts an order whose submission is uncertain. The order stays submitting, and its status is queried again later.',
                $order,
                $backoff,
                $now,
                $contradiction,
            );

            return;
        } catch (OrderChangedConcurrentlyException) {
            // Another run or a fill changed the order at the same moment; the next run sees the result.
            $this->logger->info('Another operation changed the order at the same time, so the next run of the submission resolution handles it.', [
                'signalId' => $order->tradeSignalId->toString(),
                'orderId' => $order->id->toString(),
                'clientOrderId' => $clientOrderId->toString(),
            ]);

            return;
        }
        if ($resolved) {
            $this->store->forget($order->id);

            return;
        }
        $this->recordFailedResolution(
            'The broker does not know an order whose submission is uncertain. The order stays submitting, and its status is queried again later.',
            $order,
            $backoff,
            $now,
        );
    }

    private function recordFailedResolution(string $message, OrderDto $order, ?SubmissionResolutionBackoff $backoff, DateTimeImmutable $now, ?Throwable $exception = null): void
    {
        $next = SubmissionResolutionBackoff::afterFailure($order->id, $backoff, $now, $this->schedule);
        $this->store->save($next);
        $context = [
            'signalId' => $order->tradeSignalId->toString(),
            'orderId' => $order->id->toString(),
            'clientOrderId' => ClientOrderId::of($order->id)->toString(),
            'failedResolutions' => $next->failedResolutions,
            'nextQueryAt' => $next->nextQueryAt->format(DATE_ATOM),
        ];
        if ($exception !== null) {
            $context['exception'] = $exception;
        }
        $this->logger->error($message, $context);
    }
}
