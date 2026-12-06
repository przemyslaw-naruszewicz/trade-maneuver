<?php

declare(strict_types=1);

namespace Tests\Feature\Trading\Order\Support;

use RuntimeException;
use TradeManeuver\Trading\Application\Audit\AuditContext;
use TradeManeuver\Trading\Domain\Order\Event\OrderApproved;

/**
 * A domain event handler of the approval that always fails, registered after the Trading handlers.
 */
final readonly class FailingOrderApprovedHandler
{
    public const string MESSAGE = 'A handler of the approval failed for the test.';

    public function handle(OrderApproved $event, AuditContext $context): void
    {
        throw new RuntimeException(self::MESSAGE);
    }
}
