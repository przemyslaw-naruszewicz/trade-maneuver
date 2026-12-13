<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Infrastructure\TradingSession;

use DateTimeImmutable;
use TradeManeuver\Trading\Application\Port\TradingSessionCalendarInterface;
use TradeManeuver\Trading\Domain\TradeSignal\ValueObject\Mic;

final readonly class StaticTradingSessionCalendar implements TradingSessionCalendarInterface
{
    /**
     * @param  array<string, mixed>  $exchanges
     */
    public function __construct(array $exchanges) {}

    public function isOpen(Mic $exchange, DateTimeImmutable $at): bool
    {
        return false;
    }

    public function nextOpening(Mic $exchange, DateTimeImmutable $after): ?DateTimeImmutable
    {
        return null;
    }
}
