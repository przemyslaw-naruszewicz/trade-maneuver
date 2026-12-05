<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Application\Order\Command\RefuseOrder;

use TradeManeuver\Trading\Application\Audit\AuditContext;
use TradeManeuver\Trading\Application\Port\CommandInterface;
use TradeManeuver\Trading\Domain\Operator\ValueObject\OperatorId;

/**
 * The operator's refusal of an order awaiting approval, with an optional note that only the audit trail keeps.
 *
 * @implements CommandInterface<null>
 */
final readonly class RefuseOrderCommand implements CommandInterface
{
    public function __construct(
        public string $orderId,
        public string $operatorId,
        public ?string $note = null,
    ) {}

    public function auditContext(): AuditContext
    {
        return AuditContext::ofOperator(new OperatorId($this->operatorId), $this->note === null ? [] : ['note' => $this->note]);
    }
}
