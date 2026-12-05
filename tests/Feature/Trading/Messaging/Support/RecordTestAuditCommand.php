<?php

declare(strict_types=1);

namespace Tests\Feature\Trading\Messaging\Support;

use TradeManeuver\Trading\Application\Audit\AuditContext;
use TradeManeuver\Trading\Application\Port\CommandInterface;

/**
 * Records one audit record for the entity, then fails or sends the next command through the bus when asked to.
 *
 * @implements CommandInterface<string>
 */
final readonly class RecordTestAuditCommand implements CommandInterface
{
    public function __construct(
        public string $entityId,
        public bool $fail = false,
        public ?self $next = null,
    ) {}

    public function auditContext(): AuditContext
    {
        return new AuditContext('phpunit');
    }
}
