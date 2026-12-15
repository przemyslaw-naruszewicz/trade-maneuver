<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Application\Order\Command\RecordOrderCancellation;

use TradeManeuver\Trading\Application\Audit\AuditContext;
use TradeManeuver\Trading\Application\Port\CommandInterface;
use TradeManeuver\Trading\Domain\Order\ValueObject\ClientOrderId;
use TradeManeuver\Trading\Domain\Order\ValueObject\ExecutedQuantity;

/**
 * The broker's confirmation that it cancelled the remainder of the order it holds under the client order identity,
 * with the quantity it executed for the order in all. Any broker gateway adapter sends it through the command bus, and
 * it may arrive more than once.
 *
 * @implements CommandInterface<null>
 */
final readonly class RecordOrderCancellationCommand implements CommandInterface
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
