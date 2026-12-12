<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Application\Order\DomainEventHandler;

use Psr\Log\LoggerInterface;
use TradeManeuver\Trading\Application\Audit\AuditContext;
use TradeManeuver\Trading\Application\Audit\AuditRecordDto;
use TradeManeuver\Trading\Application\Port\AuditTrailInterface;
use TradeManeuver\Trading\Domain\Order\Event\OrderFilled;

/**
 * Audits and logs the fill that ends an order, with the executed quantity and the identifier chain from its trade
 * signal to the broker order identity.
 */
final readonly class OrderFilledAuditHandler
{
    public function __construct(
        private AuditTrailInterface $auditTrail,
        private LoggerInterface $logger,
    ) {}

    public function handle(OrderFilled $event, AuditContext $context): void
    {
        $this->auditTrail->record(new AuditRecordDto($context->actor, $event->filledAt, 'order', $event->id->toString(), 'filled', [
            'tradeSignalId' => $event->tradeSignalId->toString(),
            'clientOrderId' => $event->clientOrderId->toString(),
            'brokerOrderId' => $event->brokerOrderId->toString(),
            'executedQuantity' => (string) $event->executedQuantity->units(),
        ]));
        $this->logger->info('An order is filled.', [
            'signalId' => $event->tradeSignalId->toString(),
            'orderId' => $event->id->toString(),
            'clientOrderId' => $event->clientOrderId->toString(),
            'brokerOrderId' => $event->brokerOrderId->toString(),
            'executedQuantity' => $event->executedQuantity->units(),
        ]);
    }
}
