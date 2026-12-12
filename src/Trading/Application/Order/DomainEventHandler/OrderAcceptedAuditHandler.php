<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Application\Order\DomainEventHandler;

use Psr\Log\LoggerInterface;
use TradeManeuver\Trading\Application\Audit\AuditContext;
use TradeManeuver\Trading\Application\Audit\AuditRecordDto;
use TradeManeuver\Trading\Application\Port\AuditTrailInterface;
use TradeManeuver\Trading\Domain\Order\Event\OrderAccepted;

/**
 * Audits and logs the broker's acceptance of an order, with the identifier chain from its trade signal to the broker
 * order identity.
 */
final readonly class OrderAcceptedAuditHandler
{
    public function __construct(
        private AuditTrailInterface $auditTrail,
        private LoggerInterface $logger,
    ) {}

    public function handle(OrderAccepted $event, AuditContext $context): void
    {
        $this->auditTrail->record(new AuditRecordDto($context->actor, $event->acceptedAt, 'order', $event->id->toString(), 'accepted', [
            'tradeSignalId' => $event->tradeSignalId->toString(),
            'clientOrderId' => $event->clientOrderId->toString(),
            'brokerOrderId' => $event->brokerOrderId->toString(),
        ]));
        $this->logger->info('The broker accepted an order.', [
            'signalId' => $event->tradeSignalId->toString(),
            'orderId' => $event->id->toString(),
            'clientOrderId' => $event->clientOrderId->toString(),
            'brokerOrderId' => $event->brokerOrderId->toString(),
        ]);
    }
}
