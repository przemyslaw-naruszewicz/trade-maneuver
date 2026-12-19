<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Application\Order\Command\CancelOrder;

use TradeManeuver\Trading\Application\Audit\AuditContext;
use TradeManeuver\Trading\Application\Port\CommandInterface;
use TradeManeuver\Trading\Domain\Operator\ValueObject\OperatorId;

/**
 * The operator's cancellation of an approved or open order.
 *
 * @implements CommandInterface<null>
 */
final readonly class CancelOrderCommand implements CommandInterface
{
    public function __construct(
        public string $orderId,
        public string $operatorId,
    ) {}

    public function auditContext(): AuditContext
    {
        return AuditContext::ofOperator(new OperatorId($this->operatorId));
    }
}
