<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Application\Order\Command\RecordOrderFill;

use TradeManeuver\Trading\Application\Audit\AuditContext;
use TradeManeuver\Trading\Application\Port\CommandInterface;
use TradeManeuver\Trading\Domain\Order\ValueObject\ClientOrderId;
use TradeManeuver\Trading\Domain\Order\ValueObject\ExecutedQuantity;

/**
 * A fill that the broker reports for the order it holds under the client order identity, with the order's executed
 * quantity after the fill, counted from the start of execution. Any broker gateway adapter sends it through the command
 * bus, and it may arrive more than once.
 *
 * @implements CommandInterface<null>
 */
final readonly class RecordOrderFillCommand implements CommandInterface
{
    public function __construct(
        public ClientOrderId $clientOrderId,
        public ExecutedQuantity $executedQuantity,
    ) {}

    public function auditContext(): AuditContext
    {
        return AuditContext::ofTradeManeuver();
    }
}
