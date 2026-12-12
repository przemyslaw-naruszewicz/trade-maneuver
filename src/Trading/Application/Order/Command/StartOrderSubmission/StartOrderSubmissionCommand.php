<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Application\Order\Command\StartOrderSubmission;

use TradeManeuver\Trading\Application\Audit\AuditContext;
use TradeManeuver\Trading\Application\Port\CommandInterface;
use TradeManeuver\Trading\Domain\Order\ValueObject\OrderId;
use TradeManeuver\Trading\Domain\Order\ValueObject\OrderSubmission;

/**
 * The first step of submitting an approved order: it commits the submission intent before the broker is called.
 *
 * @implements CommandInterface<OrderSubmission|null>
 */
final readonly class StartOrderSubmissionCommand implements CommandInterface
{
    public function __construct(public OrderId $orderId) {}

    public function auditContext(): AuditContext
    {
        return AuditContext::ofTradeManeuver();
    }
}
