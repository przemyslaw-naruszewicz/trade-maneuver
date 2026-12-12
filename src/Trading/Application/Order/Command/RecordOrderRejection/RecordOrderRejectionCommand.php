<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Application\Order\Command\RecordOrderRejection;

use TradeManeuver\Trading\Application\Audit\AuditContext;
use TradeManeuver\Trading\Application\Port\CommandInterface;
use TradeManeuver\Trading\Domain\Order\ValueObject\OrderId;
use TradeManeuver\Trading\Domain\Order\ValueObject\OrderRejection;

/**
 * Records the broker's refusal to accept a submitting order.
 *
 * @implements CommandInterface<null>
 */
final readonly class RecordOrderRejectionCommand implements CommandInterface
{
    public function __construct(
        public OrderId $orderId,
        public OrderRejection $rejection,
    ) {}

    public function auditContext(): AuditContext
    {
        return AuditContext::ofTradeManeuver();
    }
}
