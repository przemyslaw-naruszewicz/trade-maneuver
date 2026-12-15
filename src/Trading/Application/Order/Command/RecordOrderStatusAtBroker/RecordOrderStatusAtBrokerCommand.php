<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Application\Order\Command\RecordOrderStatusAtBroker;

use TradeManeuver\Trading\Application\Audit\AuditContext;
use TradeManeuver\Trading\Application\Port\CommandInterface;
use TradeManeuver\Trading\Domain\Order\ValueObject\OrderId;
use TradeManeuver\Trading\Domain\Order\ValueObject\OrderStatusAtBroker;

/**
 * Records the broker's answer to the status query for a submitting order, whose submission outcome is uncertain. It
 * returns whether the order is resolved, that is, no longer submitting.
 *
 * @implements CommandInterface<bool>
 */
final readonly class RecordOrderStatusAtBrokerCommand implements CommandInterface
{
    public function __construct(
        public OrderId $orderId,
        public OrderStatusAtBroker $statusAtBroker,
    ) {}

    public function auditContext(): AuditContext
    {
        return AuditContext::ofTradeManeuver();
    }
}
