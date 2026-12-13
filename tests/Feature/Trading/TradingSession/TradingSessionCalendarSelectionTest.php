<?php

declare(strict_types=1);

namespace Tests\Feature\Trading\TradingSession;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use TradeManeuver\Trading\Application\Port\TradingSessionCalendarInterface;
use TradeManeuver\Trading\Infrastructure\TradingSession\StaticTradingSessionCalendar;

/**
 * The configuration selects the trading session calendar adapter explicitly, and the container refuses any other
 * selection instead of falling back to a calendar of its own choice.
 */
final class TradingSessionCalendarSelectionTest extends TestCase
{
    public function test_the_static_selection_gives_the_static_calendar(): void
    {
        config(['trading.trading_session_calendar.adapter' => 'static']);

        $this->assertInstanceOf(StaticTradingSessionCalendar::class, $this->app->make(TradingSessionCalendarInterface::class));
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
