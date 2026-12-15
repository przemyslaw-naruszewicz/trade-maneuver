<?php

declare(strict_types=1);

namespace Tests\Feature\Trading\Order\Support;

use TradeManeuver\Trading\Application\Audit\AuditContext;
use TradeManeuver\Trading\Domain\Order\Event\OrderSubmissionStarted;
use TradeManeuver\Trading\Domain\Order\Repository\Exception\OrderChangedConcurrentlyException;

/**
 * A domain event handler of the start of a submission, registered after the Trading handlers, that fails for one order
 * as when another run started the order's submission at the same time, so the command that starts it rolls back.
 */
final class ConcurrentSubmissionStartHandler
{
    public static ?string $orderId = null;

    public function handle(OrderSubmissionStarted $event, AuditContext $context): void
    {
        if ($event->id->toString() === self::$orderId) {
            throw OrderChangedConcurrentlyException::withId($event->id, 1);
        }
    }
}
