<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Application\Order\DomainEventHandler;

use Psr\Log\LoggerInterface;
use TradeManeuver\Trading\Application\Audit\AuditContext;
use TradeManeuver\Trading\Application\Audit\AuditRecordDto;
use TradeManeuver\Trading\Application\Port\AuditTrailInterface;
use TradeManeuver\Trading\Domain\Order\Event\OrderLapsed;

/**
 * Audits and logs the lapse of an order when its signal validity ends, with the status it had: an order not yet
 * submitted, or a submitting order that the broker does not know, which also has its client order identity.
 */
final readonly class OrderLapsedAuditHandler
{
    public function __construct(
        private AuditTrailInterface $auditTrail,
        private LoggerInterface $logger,
    ) {}

    public function handle(OrderLapsed $event, AuditContext $context): void
    {
        $clientOrderId = $event->clientOrderId?->toString();
        $values = ['tradeSignalId' => $event->tradeSignalId->toString(), 'previousStatus' => $event->previousStatus->value];
        $logContext = ['signalId' => $event->tradeSignalId->toString(), 'orderId' => $event->id->toString()];
        if ($clientOrderId === null) {
            $this->auditTrail->record(new AuditRecordDto($context->actor, $event->lapsedAt, 'order', $event->id->toString(), 'lapsed', $values));
            $this->logger->info('The signal validity of an order not yet submitted ended, so the order lapsed.', [...$logContext, 'previousStatus' => $event->previousStatus->value]);

            return;
        }
        $this->auditTrail->record(new AuditRecordDto($context->actor, $event->lapsedAt, 'order', $event->id->toString(), 'lapsed', [...$values, 'clientOrderId' => $clientOrderId]));
        $this->logger->info('The broker does not know an order whose signal validity ended while it was submitting, so the order lapsed.', [
            ...$logContext,
            'clientOrderId' => $clientOrderId,
            'previousStatus' => $event->previousStatus->value,
        ]);
    }
}
