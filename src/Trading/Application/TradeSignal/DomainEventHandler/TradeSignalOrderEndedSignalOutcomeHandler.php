<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Application\TradeSignal\DomainEventHandler;

use Psr\Log\LoggerInterface;
use TradeManeuver\Trading\Application\Audit\AuditContext;
use TradeManeuver\Trading\Application\Audit\AuditRecordDto;
use TradeManeuver\Trading\Application\IntegrationEvent\SignalOutcomeIntegrationEvent;
use TradeManeuver\Trading\Application\Port\AuditTrailInterface;
use TradeManeuver\Trading\Application\Port\IntegrationEventPublisherInterface;
use TradeManeuver\Trading\Domain\TradeSignal\Event\TradeSignalOrderEnded;

/**
 * Records the signal outcome of an order's ending, such as an order fill: its audit record, its outbox entry for the
 * analytics application that sent the trade signal, and a log entry.
 */
final readonly class TradeSignalOrderEndedSignalOutcomeHandler
{
    public function __construct(
        private AuditTrailInterface $auditTrail,
        private IntegrationEventPublisherInterface $integrationEventPublisher,
        private LoggerInterface $logger,
    ) {}

    public function handle(TradeSignalOrderEnded $event, AuditContext $context): void
    {
        $signalId = $event->id->toString();
        $outcomeId = $event->outcome->id->toString();
        $outcome = $event->outcome->type->value;
        $executedQuantity = $event->outcome->executedQuantity?->units();
        $values = ['outcomeId' => $outcomeId, 'outcome' => $outcome];
        if ($executedQuantity !== null) {
            $values['executedQuantity'] = (string) $executedQuantity;
        }
        $this->auditTrail->record(new AuditRecordDto($context->actor, $event->outcome->occurredAt, 'trade_signal', $signalId, 'order_ended', $values));
        $this->integrationEventPublisher->publish(SignalOutcomeIntegrationEvent::of($event->id, $event->outcome, $event->source));
        $this->logger->info('The order of a trade signal ended, so the trade signal ended with its signal outcome.', [
            'signalId' => $signalId,
            ...$values,
            ...($executedQuantity === null ? [] : ['executedQuantity' => $executedQuantity]),
        ]);
    }
}
