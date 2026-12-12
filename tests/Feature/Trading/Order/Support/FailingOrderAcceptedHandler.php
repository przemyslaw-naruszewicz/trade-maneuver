<?php

declare(strict_types=1);

namespace Tests\Feature\Trading\Order\Support;

use RuntimeException;
use TradeManeuver\Trading\Application\Audit\AuditContext;
use TradeManeuver\Trading\Domain\Order\Event\OrderAccepted;

/**
 * A domain event handler of the broker's acceptance that always fails, registered after the Trading handlers, so the
 * command that records the acceptance fails.
 */
final readonly class FailingOrderAcceptedHandler
{
    public const string MESSAGE = 'A handler of the acceptance failed for the test.';

    public function handle(OrderAccepted $event, AuditContext $context): void
    {
        throw new RuntimeException(self::MESSAGE);
    }
}
