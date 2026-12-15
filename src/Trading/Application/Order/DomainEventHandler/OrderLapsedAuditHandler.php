<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Application\Order\DomainEventHandler;

use Psr\Log\LoggerInterface;
use TradeManeuver\Trading\Application\Audit\AuditContext;
use TradeManeuver\Trading\Application\Audit\AuditRecordDto;
use TradeManeuver\Trading\Application\Port\AuditTrailInterface;
use TradeManeuver\Trading\Domain\Order\Event\OrderLapsed;

/**
 * Audits and logs the lapse of an order not yet submitted when its signal validity ends, with the status it had.
 */
final readonly class OrderLapsedAuditHandler
{
    public function __construct(
        private AuditTrailInterface $auditTrail,
        private LoggerInterface $logger,
    ) {}

    public function handle(OrderLapsed $event, AuditContext $context): void
    {
        $this->auditTrail->record(new AuditRecordDto($context->actor, $event->lapsedAt, 'order', $event->id->toString(), 'lapsed', [
            'tradeSignalId' => $event->tradeSignalId->toString(),
            'previousStatus' => $event->previousStatus->value,
        ]));
        $this->logger->info('The signal validity of an order not yet submitted ended, so the order lapsed.', [
            'signalId' => $event->tradeSignalId->toString(),
            'orderId' => $event->id->toString(),
            'previousStatus' => $event->previousStatus->value,
        ]);
    }
}
