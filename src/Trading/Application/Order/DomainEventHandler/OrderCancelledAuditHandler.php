<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Application\Order\DomainEventHandler;

use Psr\Log\LoggerInterface;
use TradeManeuver\Trading\Application\Audit\AuditContext;
use TradeManeuver\Trading\Application\Audit\AuditRecordDto;
use TradeManeuver\Trading\Application\Port\AuditTrailInterface;
use TradeManeuver\Trading\Domain\Order\Event\OrderCancelled;

/**
 * Audits and logs the cancellation that ends an order, with the executed quantity, the reason Trade Maneuver had for
 * it, if any, and the identifier chain from its trade signal to the broker order identity. An order the operator
 * cancelled before its submission never reached the broker, so its chain ends at the order.
 */
final readonly class OrderCancelledAuditHandler
{
    public function __construct(
        private AuditTrailInterface $auditTrail,
        private LoggerInterface $logger,
    ) {}

    public function handle(OrderCancelled $event, AuditContext $context): void
    {
        $chain = ['tradeSignalId' => $event->tradeSignalId->toString()];
        if ($event->clientOrderId !== null) {
            $chain['clientOrderId'] = $event->clientOrderId->toString();
        }
        if ($event->brokerOrderId !== null) {
            $chain['brokerOrderId'] = $event->brokerOrderId->toString();
        }
        $reason = $event->reason === null ? [] : ['reason' => $event->reason->value];
        $executedQuantity = $event->executedQuantity->units();
        $this->auditTrail->record(new AuditRecordDto($context->actor, $event->cancelledAt, 'order', $event->id->toString(), 'cancelled', [
            ...$chain,
            'executedQuantity' => (string) $executedQuantity,
            ...$reason,
        ]));
        $logContext = ['signalId' => $chain['tradeSignalId'], 'orderId' => $event->id->toString()];
        unset($chain['tradeSignalId']);
        $this->logger->info($event->reason === null ? 'The broker cancelled an order on its own.' : 'An order ended as cancelled.', [
            ...$logContext,
            ...$chain,
            'executedQuantity' => $executedQuantity,
            ...$reason,
        ]);
    }
}
