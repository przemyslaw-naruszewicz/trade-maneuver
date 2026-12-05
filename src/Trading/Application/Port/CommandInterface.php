<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Application\Port;

use TradeManeuver\Trading\Application\Audit\AuditContext;

/**
 * A Trading command that the command bus runs in one transaction. Its audit context names the actor that sends it.
 *
 * @template TResult the result of the command's handler
 */
interface CommandInterface
{
    public function auditContext(): AuditContext;
}
