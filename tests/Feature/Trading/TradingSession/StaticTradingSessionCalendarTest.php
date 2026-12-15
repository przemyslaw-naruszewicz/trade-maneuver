<?php

declare(strict_types=1);

namespace Tests\Feature\Trading\TradingSession;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use TradeManeuver\Trading\Domain\TradeSignal\ValueObject\Mic;
use TradeManeuver\Trading\Infrastructure\TradingSession\StaticTradingSessionCalendar;

/**
 * The static trading session calendar with the configuration of the fictional exchange DEMO: Monday to Friday, 09:00
 * to 17:30 in Europe/Warsaw, with no closed dates unless a test adds one. 9 November 2026 is a Monday, in winter time.
 */
final class StaticTradingSessionCalendarTest extends TestCase
{
    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function times(): iterable
    {
        yield 'the opening time' => ['2026-11-09 09:00:00', true];
        yield 'the last second before the closing time' => ['2026-11-09 17:29:59', true];
        yield 'the last second before the opening time' => ['2026-11-09 08:59:59', false];
        yield 'the closing time' => ['2026-11-09 17:30:00', false];
        yield 'a Saturday' => ['2026-11-14 12:00:00', false];
        yield 'a Sunday' => ['2026-11-15 12:00:00', false];
        yield 'a Friday' => ['2026-11-13 12:00:00', true];
        yield 'the closed date' => ['2026-11-11 12:00:00', false];
        yield 'the day after the closed date' => ['2026-11-12 12:00:00', true];
    }

    #[DataProvider('times')]
    public function test_a_session_of_demo_is_open_on_a_trading_day_from_the_opening_time_until_before_the_closing_time(string $warsawTime, bool $open): void
    {
        $calendar = $this->calendarWithTheClosedDate('2026-11-11');

        $this->assertSame($open, $calendar->isOpen(new Mic('DEMO'), self::warsaw($warsawTime)));
    }

    public function test_the_session_hours_are_in_the_time_zone_of_the_exchange(): void
    {
        $calendar = $this->calendar();
        $demo = new Mic('DEMO');

        $this->assertTrue($calendar->isOpen($demo, new DateTimeImmutable('2026-11-09T08:00:00Z')), '09:00 in Warsaw in winter time is 08:00 UTC.');
        $this->assertFalse($calendar->isOpen($demo, new DateTimeImmutable('2026-11-09T07:59:59Z')));
        $this->assertTrue($calendar->isOpen($demo, new DateTimeImmutable('2026-07-01T07:00:00Z')), '09:00 in Warsaw in summer time is 07:00 UTC.');
        $this->assertFalse($calendar->isOpen($demo, new DateTimeImmutable('2026-07-01T15:30:00Z')), '17:30 in Warsaw in summer time is 15:30 UTC.');
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function nextOpenings(): iterable
    {
        yield 'before the opening on a trading day' => ['2026-11-09 08:59:59', '2026-11-09T09:00:00+01:00'];
        yield 'at the opening' => ['2026-11-09 09:00:00', '2026-11-10T09:00:00+01:00'];
        yield 'during a session' => ['2026-11-09 12:00:00', '2026-11-10T09:00:00+01:00'];
        yield 'after the closing on the day before the closed date' => ['2026-11-10 17:30:00', '2026-11-12T09:00:00+01:00'];
        yield 'after the closing on a Friday' => ['2026-11-13 17:30:00', '2026-11-16T09:00:00+01:00'];
        yield 'on a Saturday' => ['2026-11-14 10:00:00', '2026-11-16T09:00:00+01:00'];
    }

    #[DataProvider('nextOpenings')]
    public function test_the_next_session_of_demo_opens_on_the_next_trading_day_that_is_not_closed(string $warsawTime, string $nextOpening): void
    {
        $calendar = $this->calendarWithTheClosedDate('2026-11-11');

        $this->assertSame($nextOpening, $calendar->nextOpening(new Mic('DEMO'), self::warsaw($warsawTime))?->format(DATE_ATOM));
    }

    public function test_an_exchange_without_trading_days_has_no_session(): void
    {
        $exchanges = $this->demoConfiguration();
        $exchanges['DEMO']['trading_days'] = [];
        $calendar = new StaticTradingSessionCalendar($exchanges);

        $this->assertFalse($calendar->isOpen(new Mic('DEMO'), self::warsaw('2026-11-09 12:00:00')));
        $this->assertNull($calendar->nextOpening(new Mic('DEMO'), self::warsaw('2026-11-09 12:00:00')));
    }

    /**
     * @return iterable<string, array{string, mixed, string}>
     */
    public static function invalidConfigurations(): iterable
    {
        yield 'no trading days' => ['trading_days', null, 'The trading session calendar of the exchange "DEMO" must list its trading days.'];
        yield 'day 0' => ['trading_days', ['0'], 'The trading session calendar of the exchange "DEMO" has the trading day "0", which is not an ISO-8601 day number from 1 to 7.'];
        yield 'day 8' => ['trading_days', ['1', '8'], 'The trading session calendar of the exchange "DEMO" has the trading day "8", which is not an ISO-8601 day number from 1 to 7.'];
        yield 'a day name' => ['trading_days', ['mon'], 'The trading session calendar of the exchange "DEMO" has the trading day "mon", which is not an ISO-8601 day number from 1 to 7.'];
        yield 'an opening time without minutes' => ['opens_at', '9', 'The trading session calendar of the exchange "DEMO" has the opens_at "9", which is not a time in the format HH:MM.'];
        yield 'a closing time after 23:59' => ['closes_at', '24:00', 'The trading session calendar of the exchange "DEMO" has the closes_at "24:00", which is not a time in the format HH:MM.'];
        yield 'a closing time before the opening time' => ['closes_at', '08:59', 'The trading session calendar of the exchange "DEMO" has an opening time that is not before its closing time.'];
        yield 'a closing time equal to the opening time' => ['closes_at', '09:00', 'The trading session calendar of the exchange "DEMO" has an opening time that is not before its closing time.'];
        yield 'an unknown time zone' => ['time_zone', 'Europe/Demo', 'The trading session calendar of the exchange "DEMO" has the time zone "Europe/Demo", which is not a known time zone.'];
        yield 'no closed dates' => ['closed_dates', null, 'The trading session calendar of the exchange "DEMO" must list its closed dates.'];
        yield 'a closed date that does not exist' => ['closed_dates', ['2026-02-30'], 'The trading session calendar of the exchange "DEMO" has the closed date "2026-02-30", which is not a date in the format YYYY-MM-DD.'];
        yield 'a closed date in another format' => ['closed_dates', ['11/11/2026'], 'The trading session calendar of the exchange "DEMO" has the closed date "11/11/2026", which is not a date in the format YYYY-MM-DD.'];
        yield 'a closed date that is a number' => ['closed_dates', [20261111], 'The trading session calendar of the exchange "DEMO" has the closed date "int", which is not a date in the format YYYY-MM-DD.'];
        yield 'no opening time' => ['opens_at', null, 'The trading session calendar of the exchange "DEMO" has the opens_at "null", which is not a time in the format HH:MM.'];
    }

    public function test_sunday_is_trading_day_7(): void
    {
        $exchanges = $this->demoConfiguration();
        $exchanges['DEMO']['trading_days'] = ['7'];
        $calendar = new StaticTradingSessionCalendar($exchanges);

        $this->assertTrue($calendar->isOpen(new Mic('DEMO'), self::warsaw('2026-11-15 12:00:00')));
        $this->assertFalse($calendar->isOpen(new Mic('DEMO'), self::warsaw('2026-11-16 12:00:00')));
        $this->assertSame('2026-11-22T09:00:00+01:00', $calendar->nextOpening(new Mic('DEMO'), self::warsaw('2026-11-15 12:00:00'))?->format(DATE_ATOM));
    }

    public function test_every_configured_closed_date_has_no_session(): void
    {
        $exchanges = $this->demoConfiguration();
        $exchanges['DEMO']['closed_dates'] = ['2026-11-10', '2026-11-11'];
        $calendar = new StaticTradingSessionCalendar($exchanges);

        $this->assertFalse($calendar->isOpen(new Mic('DEMO'), self::warsaw('2026-11-10 12:00:00')));
        $this->assertFalse($calendar->isOpen(new Mic('DEMO'), self::warsaw('2026-11-11 12:00:00')));
        $this->assertSame('2026-11-12T09:00:00+01:00', $calendar->nextOpening(new Mic('DEMO'), self::warsaw('2026-11-09 12:00:00'))?->format(DATE_ATOM));
    }

    #[DataProvider('invalidConfigurations')]
    public function test_an_invalid_configuration_is_refused_with_a_clear_error(string $key, mixed $value, string $message): void
    {
        $exchanges = $this->demoConfiguration();
        $exchanges['DEMO'][$key] = $value;

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        new StaticTradingSessionCalendar($exchanges);
    }

    public function test_an_exchange_without_trading_hours_is_refused_with_a_clear_error(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The trading session calendar has no trading hours for the exchange "DEM0"; add them to trading.trading_session_calendar.exchanges.');

        $this->calendar()->isOpen(new Mic('DEM0'), self::warsaw('2026-11-09 12:00:00'));
    }

    private function calendar(): StaticTradingSessionCalendar
    {
        return new StaticTradingSessionCalendar($this->demoConfiguration());
    }

    private function calendarWithTheClosedDate(string $date): StaticTradingSessionCalendar
    {
        $exchanges = $this->demoConfiguration();
        $exchanges['DEMO']['closed_dates'] = [$date];

        return new StaticTradingSessionCalendar($exchanges);
    }

    /**
     * @return array<string, array<string, mixed>> the default configuration of the exchanges, as config.php reads it
     */
    private function demoConfiguration(): array
    {
        $exchanges = config('trading.trading_session_calendar.exchanges');
        $this->assertIsArray($exchanges);
        $this->assertSame(
            ['trading_days' => ['1', '2', '3', '4', '5'], 'opens_at' => '09:00', 'closes_at' => '17:30', 'time_zone' => 'Europe/Warsaw', 'closed_dates' => []],
            $exchanges['DEMO'],
            'The default configuration of DEMO was expected.',
        );

        return $exchanges;
    }

    private static function warsaw(string $time): DateTimeImmutable
    {
        return new DateTimeImmutable($time, new DateTimeZone('Europe/Warsaw'));
    }
}
