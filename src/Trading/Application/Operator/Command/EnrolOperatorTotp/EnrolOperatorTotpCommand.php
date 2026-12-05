<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Application\Operator\Command\EnrolOperatorTotp;

use TradeManeuver\Trading\Application\Audit\AuditContext;
use TradeManeuver\Trading\Application\Port\CommandInterface;

/**
 * @implements CommandInterface<TotpEnrolmentDto>
 */
final readonly class EnrolOperatorTotpCommand implements CommandInterface
{
    public function __construct(
        public string $actor,
        public string $email,
    ) {}

    public function auditContext(): AuditContext
    {
        return new AuditContext($this->actor);
    }
}
