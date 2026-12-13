<?php

declare(strict_types=1);

namespace Tests\Feature\Trading\TradingSession;

use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use TradeManeuver\Trading\Application\Port\TradingSessionCalendarInterface;
use TradeManeuver\Trading\Domain\TradeSignal\ValueObject\Mic;

/**
 * The configuration selects the trading session calendar adapter explicitly, and the container refuses any other
 * selection instead of falling back to a calendar of its own choice.
 */
final class TradingSessionCalendarSelectionTest extends TestCase
{
    public function test_the_static_selection_gives_the_calendar_of_the_static_configuration(): void
    {
        config(['trading.trading_session_calendar.adapter' => 'static']);
        config(['trading.trading_session_calendar.exchanges.DEMO.closed_dates' => ['2026-11-10']]);

        $calendar = $this->app->make(TradingSessionCalendarInterface::class);

        $this->assertTrue($calendar->isOpen(new Mic('DEMO'), new DateTimeImmutable('2026-11-09T08:00:00Z')), 'DEMO opens at 09:00 in Warsaw.');
        $this->assertFalse($calendar->isOpen(new Mic('DEMO'), new DateTimeImmutable('2026-11-10T08:00:00Z')), 'The configured closed date was expected.');
    }

    /**
     * @return iterable<string, array{mixed, string}>
     */
    public static function refusedSelections(): iterable
    {
        $expected = 'TRADING_SESSION_CALENDAR must select the trading session calendar adapter "static", and it %s.';
        yield 'missing' => [null, sprintf($expected, 'is not set')];
        yield 'empty' => ['', sprintf($expected, 'is not set')];
        yield 'the test fake' => ['fake', sprintf($expected, 'is "fake"')];
        yield 'an unknown adapter' => ['demo', sprintf($expected, 'is "demo"')];
        yield 'a value that is not a name' => [true, sprintf($expected, 'is "bool"')];
    }

    #[DataProvider('refusedSelections')]
    public function test_a_missing_or_unknown_selection_fails_with_a_clear_error_and_gives_no_calendar(mixed $selection, string $message): void
    {
        config(['trading.trading_session_calendar.adapter' => $selection]);

        $calendar = null;
        $failure = null;
        try {
            $calendar = $this->app->make(TradingSessionCalendarInterface::class);
        } catch (InvalidArgumentException $exception) {
            $failure = $exception;
        }

        $this->assertNull($calendar, 'No calendar was expected, the test fake included.');
        $this->assertSame($message, $failure?->getMessage());
    }
}
