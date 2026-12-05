<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Application\Operator\Command\ConfirmOperatorTotpCode;

use TradeManeuver\Trading\Application\Audit\AuditContext;
use TradeManeuver\Trading\Application\Port\CommandInterface;
use TradeManeuver\Trading\Domain\Operator\ValueObject\OperatorId;

/**
 * @implements CommandInterface<null>
 */
final readonly class ConfirmOperatorTotpCodeCommand implements CommandInterface
{
    public function __construct(
        public string $operatorId,
        #[\SensitiveParameter] public string $code,
    ) {}

    public function auditContext(): AuditContext
    {
        return AuditContext::ofOperator(new OperatorId($this->operatorId));
    }
}
