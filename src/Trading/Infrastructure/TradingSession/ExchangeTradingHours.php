<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Infrastructure\TradingSession;

use DateTimeImmutable;
use DateTimeZone;
use Exception;
use InvalidArgumentException;

/**
 * The regular trading hours of one exchange: a session opens on each trading day that is not a closed date, from the
 * opening time inclusive to the closing time exclusive, in the exchange's time zone.
 */
final readonly class ExchangeTradingHours
{
    private const string TIME_PATTERN = '/^([01]\d|2[0-3]):[0-5]\d$/D';

    private const string DATE_FORMAT = 'Y-m-d';

    /**
     * @param  list<int>  $tradingDays  ISO-8601 day numbers
     * @param  string  $opensAt  HH:MM
     * @param  string  $closesAt  HH:MM
     * @param  list<string>  $closedDates  YYYY-MM-DD
     */
    private function __construct(
        private array $tradingDays,
        private string $opensAt,
        private string $closesAt,
        private DateTimeZone $timeZone,
        private array $closedDates,
    ) {}

    /**
     * @throws InvalidArgumentException when a value of the configuration is missing or invalid
     */
    public static function fromConfiguration(string $mic, mixed $configuration): self
    {
        if (! is_array($configuration)) {
            throw self::invalid($mic, 'must be a list of trading hours');
        }
        $opensAt = self::timeOf($mic, 'opens_at', $configuration['opens_at'] ?? null);
        $closesAt = self::timeOf($mic, 'closes_at', $configuration['closes_at'] ?? null);
        // Both times have the format HH:MM, so their text sorts as the times do.
        if ($opensAt >= $closesAt) {
            throw self::invalid($mic, 'has an opening time that is not before its closing time');
        }

        return new self(
            self::tradingDaysOf($mic, $configuration['trading_days'] ?? null),
            $opensAt,
            $closesAt,
            self::timeZoneOf($mic, $configuration['time_zone'] ?? null),
            self::closedDatesOf($mic, $configuration['closed_dates'] ?? null),
        );
    }

    public function isOpenAt(DateTimeImmutable $at): bool
    {
        $local = $at->setTimezone($this->timeZone);

        return $this->isSessionDay($local) && $local >= $local->modify($this->opensAt) && $local < $local->modify($this->closesAt);
    }

    /**
     * The opening of the first session after the given time, in the exchange's time zone, or null without trading days.
     */
    public function nextOpeningAfter(DateTimeImmutable $after): ?DateTimeImmutable
    {
        if ($this->tradingDays === []) {
            return null;
        }
        // Every week has a trading day, and only finitely many dates are closed, so the search ends.
        $opening = $after->setTimezone($this->timeZone)->modify($this->opensAt);
        while ($opening <= $after || ! $this->isSessionDay($opening)) {
            $opening = $opening->modify('+1 day');
        }

        return $opening;
    }

    private function isSessionDay(DateTimeImmutable $local): bool
    {
        return in_array((int) $local->format('N'), $this->tradingDays, true)
            && ! in_array($local->format(self::DATE_FORMAT), $this->closedDates, true);
    }

    /**
     * @return list<int>
     */
    private static function tradingDaysOf(string $mic, mixed $value): array
    {
        if (! is_array($value)) {
            throw self::invalid($mic, 'must list its trading days');
        }
        $tradingDays = [];
        foreach ($value as $day) {
            $number = filter_var($day, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 7]]);
            if (! is_int($number)) {
                throw self::invalid($mic, sprintf('has the trading day "%s", which is not an ISO-8601 day number from 1 to 7', self::text($day)));
            }
            $tradingDays[] = $number;
        }

        return $tradingDays;
    }

    private static function timeOf(string $mic, string $key, mixed $value): string
    {
        if (! is_string($value) || preg_match(self::TIME_PATTERN, $value) !== 1) {
            throw self::invalid($mic, sprintf('has the %s "%s", which is not a time in the format HH:MM', $key, self::text($value)));
        }

        return $value;
    }

    private static function timeZoneOf(string $mic, mixed $value): DateTimeZone
    {
        try {
            return new DateTimeZone(is_string($value) ? $value : '');
        } catch (Exception $invalid) {
            throw self::invalid($mic, sprintf('has the time zone "%s", which is not a known time zone', self::text($value)), $invalid);
        }
    }

    /**
     * @return list<string>
     */
    private static function closedDatesOf(string $mic, mixed $value): array
    {
        if (! is_array($value)) {
            throw self::invalid($mic, 'must list its closed dates');
        }
        $closedDates = [];
        foreach ($value as $date) {
            $parsed = is_string($date) ? DateTimeImmutable::createFromFormat(self::DATE_FORMAT, $date) : false;
            if ($parsed === false || $parsed->format(self::DATE_FORMAT) !== $date) {
                throw self::invalid($mic, sprintf('has the closed date "%s", which is not a date in the format YYYY-MM-DD', self::text($date)));
            }
            $closedDates[] = $date;
        }

        return $closedDates;
    }

    private static function invalid(string $mic, string $problem, ?Exception $previous = null): InvalidArgumentException
    {
        return new InvalidArgumentException(sprintf('The trading session calendar of the exchange "%s" %s.', $mic, $problem), previous: $previous);
    }

    /**
     * A configured value for an error message: a string as it is, anything else by its type.
     */
    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : get_debug_type($value);
    }
}
