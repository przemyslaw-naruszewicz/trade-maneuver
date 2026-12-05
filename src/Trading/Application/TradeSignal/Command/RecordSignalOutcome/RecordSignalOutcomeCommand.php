<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Application\TradeSignal\Command\RecordSignalOutcome;

use TradeManeuver\Trading\Application\Audit\AuditContext;
use TradeManeuver\Trading\Application\Port\CommandInterface;
use TradeManeuver\Trading\Domain\Order\ValueObject\OrderId;

/**
 * Records the signal outcome of the trade signal of an order that reached a terminal status.
 *
 * @implements CommandInterface<null>
 */
final readonly class RecordSignalOutcomeCommand implements CommandInterface
{
    public function __construct(public OrderId $orderId) {}

    public function auditContext(): AuditContext
    {
        return AuditContext::ofTradeManeuver();
    }
}
