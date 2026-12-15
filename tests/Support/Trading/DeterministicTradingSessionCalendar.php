<?php

declare(strict_types=1);

namespace Tests\Support\Trading;

use DateTimeImmutable;
use TradeManeuver\Trading\Application\Port\TradingSessionCalendarInterface;
use TradeManeuver\Trading\Domain\TradeSignal\ValueObject\Mic;

/**
 * The trading session calendar that tests script: an exchange has only the trading sessions a test lists for it, and
 * one with none listed is open at any time, so that a test about something else submits its orders at once.
 */
final class DeterministicTradingSessionCalendar implements TradingSessionCalendarInterface
{
    /** @var array<string, list<array{opensAt: DateTimeImmutable, closesAt: DateTimeImmutable}>> sessions by MIC */
    private array $sessions = [];

    public function listSession(string $mic, DateTimeImmutable $opensAt, DateTimeImmutable $closesAt): void
    {
        $this->sessions[$mic][] = ['opensAt' => $opensAt, 'closesAt' => $closesAt];
    }

    public function isOpen(Mic $exchange, DateTimeImmutable $at): bool
    {
        $sessions = $this->sessions[$exchange->code()] ?? null;
        if ($sessions === null) {
            return true;
        }
        foreach ($sessions as $session) {
            if ($at >= $session['opensAt'] && $at < $session['closesAt']) {
                return true;
            }
        }

        return false;
    }

    public function nextOpening(Mic $exchange, DateTimeImmutable $after): ?DateTimeImmutable
    {
        $next = null;
        foreach ($this->sessions[$exchange->code()] ?? [] as $session) {
            if ($session['opensAt'] > $after && ($next === null || $session['opensAt'] < $next)) {
                $next = $session['opensAt'];
            }
        }

        return $next;
    }
}
