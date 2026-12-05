<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Application\Operator\Command\ResetOperatorPassword;

use TradeManeuver\Trading\Application\Audit\AuditContext;
use TradeManeuver\Trading\Application\Port\CommandInterface;

/**
 * @implements CommandInterface<null>
 */
final readonly class ResetOperatorPasswordCommand implements CommandInterface
{
    public function __construct(
        public string $actor,
        public string $email,
        #[\SensitiveParameter] public string $password,
    ) {}

    public function auditContext(): AuditContext
    {
        return new AuditContext($this->actor);
    }
}
