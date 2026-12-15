<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Application\Order\Command\EndOrderSignalValidity;

use TradeManeuver\Trading\Application\Audit\AuditContext;
use TradeManeuver\Trading\Application\Port\CommandInterface;
use TradeManeuver\Trading\Domain\Order\ValueObject\ClientOrderId;
use TradeManeuver\Trading\Domain\Order\ValueObject\OrderId;

/**
 * The step of the time event "signal validity ends" for one order whose signal validity ended. It returns the client
 * order identity whose cancellation the broker then receives, or null when nothing is cancelled at the broker.
 *
 * @implements CommandInterface<ClientOrderId|null>
 */
final readonly class EndOrderSignalValidityCommand implements CommandInterface
{
    public function __construct(public OrderId $orderId) {}

    public function auditContext(): AuditContext
    {
        return AuditContext::ofTradeManeuver();
    }
}
