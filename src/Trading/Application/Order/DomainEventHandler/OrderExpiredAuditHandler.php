<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Application\Order\DomainEventHandler;

use Psr\Log\LoggerInterface;
use TradeManeuver\Trading\Application\Audit\AuditContext;
use TradeManeuver\Trading\Application\Audit\AuditRecordDto;
use TradeManeuver\Trading\Application\Port\AuditTrailInterface;
use TradeManeuver\Trading\Domain\Order\Event\OrderExpired;

/**
 * Audits and logs the expiry that ends an order once the broker confirms the cancellation of its remainder, with the
 * executed quantity and the identifier chain from its trade signal to the broker order identity.
 */
final readonly class OrderExpiredAuditHandler
{
    public function __construct(
        private AuditTrailInterface $auditTrail,
        private LoggerInterface $logger,
    ) {}

    public function handle(OrderExpired $event, AuditContext $context): void
    {
        $this->auditTrail->record(new AuditRecordDto($context->actor, $event->expiredAt, 'order', $event->id->toString(), 'expired', [
            'tradeSignalId' => $event->tradeSignalId->toString(),
            'clientOrderId' => $event->clientOrderId->toString(),
            'brokerOrderId' => $event->brokerOrderId->toString(),
            'executedQuantity' => (string) $event->executedQuantity->units(),
        ]));
        $this->logger->info('An order expired.', [
            'signalId' => $event->tradeSignalId->toString(),
            'orderId' => $event->id->toString(),
            'clientOrderId' => $event->clientOrderId->toString(),
            'brokerOrderId' => $event->brokerOrderId->toString(),
            'executedQuantity' => $event->executedQuantity->units(),
        ]);
    }
}
