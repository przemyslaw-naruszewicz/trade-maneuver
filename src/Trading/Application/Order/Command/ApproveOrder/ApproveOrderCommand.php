<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Application\Order\Command\ApproveOrder;

use TradeManeuver\Trading\Application\Audit\AuditContext;
use TradeManeuver\Trading\Application\Port\CommandInterface;
use TradeManeuver\Trading\Domain\Operator\ValueObject\OperatorId;

/**
 * The operator's approval of an order awaiting approval. A new limit price is an amount in the order currency; without
 * one, the order keeps its limit price and quantity. The operator cannot change the instrument, the order amount, or the quantity, so the command has no
 * place for them.
 *
 * @implements CommandInterface<null>
 */
final readonly class ApproveOrderCommand implements CommandInterface
{
    public function __construct(
        public string $orderId,
        public string $operatorId,
        public ?string $newLimitPriceAmount = null,
    ) {}

    public function auditContext(): AuditContext
    {
        return AuditContext::ofOperator(new OperatorId($this->operatorId));
    }
}
