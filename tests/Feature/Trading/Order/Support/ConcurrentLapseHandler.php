<?php

declare(strict_types=1);

namespace Tests\Feature\Trading\Order\Support;

use TradeManeuver\Trading\Application\Audit\AuditContext;
use TradeManeuver\Trading\Domain\Order\Event\OrderLapsed;
use TradeManeuver\Trading\Domain\Order\Repository\Exception\OrderChangedConcurrentlyException;

/**
 * A domain event handler of a lapse, registered after the Trading handlers, that fails for one order as when another
 * operation changed the order at the same time, so the command that lapses it rolls back.
 */
final class ConcurrentLapseHandler
{
    public static ?string $orderId = null;

    public function handle(OrderLapsed $event, AuditContext $context): void
    {
        if ($event->id->toString() === self::$orderId) {
            throw OrderChangedConcurrentlyException::withId($event->id, 1);
        }
    }
}
