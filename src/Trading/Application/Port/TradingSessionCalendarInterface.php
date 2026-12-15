<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Application\Port;

use DateTimeImmutable;
use TradeManeuver\Trading\Domain\TradeSignal\ValueObject\Mic;

/**
 * The regular trading sessions of the exchanges, without pre-market and after-hours trading.
 */
interface TradingSessionCalendarInterface
{
    /**
     * Whether a regular trading session of the exchange is open at the given time.
     */
    public function isOpen(Mic $exchange, DateTimeImmutable $at): bool;

    /**
     * When the first regular trading session of the exchange that opens after the given time opens; null when the
     * exchange has no trading days.
     */
    public function nextOpening(Mic $exchange, DateTimeImmutable $after): ?DateTimeImmutable;
}
