<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Application\Order\Command\RecordOrderAcceptance;

use TradeManeuver\Trading\Application\Audit\AuditContext;
use TradeManeuver\Trading\Application\Port\CommandInterface;
use TradeManeuver\Trading\Domain\Order\ValueObject\BrokerOrderId;
use TradeManeuver\Trading\Domain\Order\ValueObject\OrderId;

/**
 * Records the broker's acceptance of a submitting order under the broker order identity.
 *
 * @implements CommandInterface<null>
 */
final readonly class RecordOrderAcceptanceCommand implements CommandInterface
{
    public function __construct(
        public OrderId $orderId,
        public BrokerOrderId $brokerOrderId,
    ) {}

    public function auditContext(): AuditContext
    {
        return AuditContext::ofTradeManeuver();
    }
}
