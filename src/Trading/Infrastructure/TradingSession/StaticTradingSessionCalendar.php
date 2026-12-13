<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Infrastructure\TradingSession;

use DateTimeImmutable;
use InvalidArgumentException;
use TradeManeuver\Trading\Application\Port\TradingSessionCalendarInterface;
use TradeManeuver\Trading\Domain\TradeSignal\ValueObject\Mic;

/**
 * The trading session calendar of a static configuration, which lists the trading hours of each exchange by MIC.
 */
final readonly class StaticTradingSessionCalendar implements TradingSessionCalendarInterface
{
    /** @var array<string, ExchangeTradingHours> by MIC */
    private array $exchanges;

    /**
     * @param  array<array-key, mixed>  $exchanges  the configuration of each exchange by MIC, as config.php reads it
     *
     * @throws InvalidArgumentException when the configuration of an exchange is invalid
     */
    public function __construct(array $exchanges)
    {
        $tradingHours = [];
        foreach ($exchanges as $mic => $configuration) {
            $tradingHours[(string) $mic] = ExchangeTradingHours::fromConfiguration((string) $mic, $configuration);
        }
        $this->exchanges = $tradingHours;
    }

    public function isOpen(Mic $exchange, DateTimeImmutable $at): bool
    {
        return $this->tradingHoursOf($exchange)->isOpenAt($at);
    }

    public function nextOpening(Mic $exchange, DateTimeImmutable $after): ?DateTimeImmutable
    {
        return $this->tradingHoursOf($exchange)->nextOpeningAfter($after);
    }

    /**
     * @throws InvalidArgumentException when the configuration lists no trading hours for the exchange
     */
    private function tradingHoursOf(Mic $exchange): ExchangeTradingHours
    {
        return $this->exchanges[$exchange->code()] ?? throw new InvalidArgumentException(sprintf(
            'The trading session calendar has no trading hours for the exchange "%s"; add them to trading.trading_session_calendar.exchanges.',
            $exchange->code(),
        ));
    }
}
