<?php

declare(strict_types=1);

namespace Tests\Support\Trading;

use Brick\Money\Currency;
use TradeManeuver\Trading\Application\Port\BrokerGatewayInterface;
use TradeManeuver\Trading\Application\Port\CommandBusInterface;
use TradeManeuver\Trading\Application\Port\Exception\BrokerUnavailableException;
use TradeManeuver\Trading\Domain\Order\ValueObject\BrokerOrderId;
use TradeManeuver\Trading\Domain\Order\ValueObject\OrderSubmission;
use TradeManeuver\Trading\Domain\TradeSignal\ValueObject\Instrument;
use TradeManeuver\Trading\Domain\TradeSignal\ValueObject\InstrumentListing;

/**
 * The broker gateway that tests script: it knows only the instruments a test lists and fails the lookups a test asks
 * it to fail.
 */
final class DeterministicBrokerGateway implements BrokerGatewayInterface
{
    /** @var array<string, InstrumentListing> listings by symbol and MIC */
    private array $listings = [];

    private int $lookupsToTimeOut = 0;

    private int $lookups = 0;

    /** @var (callable(): void)|null */
    private $duringNextLookup = null;

    public function listAvailable(string $symbol, string $mic, string $quoteCurrency): void
    {
        $this->listings[self::keyOf($symbol, $mic)] = InstrumentListing::available(Currency::of($quoteCurrency));
    }

    public function listUnavailable(string $symbol, string $mic, string $quoteCurrency): void
    {
        $this->listings[self::keyOf($symbol, $mic)] = InstrumentListing::unavailable(Currency::of($quoteCurrency));
    }

    public function timeOutNextLookups(int $count): void
    {
        $this->lookupsToTimeOut = $count;
    }

    /**
     * Runs the callback inside the next lookup, for example a concurrent evaluation of the same trade signal.
     *
     * @param  callable(): void  $callback
     */
    public function duringNextLookup(callable $callback): void
    {
        $this->duringNextLookup = $callback;
    }

    public function lookups(): int
    {
        return $this->lookups;
    }

    public function lookUpInstrument(Instrument $instrument): ?InstrumentListing
    {
        $this->lookups++;
        $callback = $this->duringNextLookup;
        $this->duringNextLookup = null;
        if ($callback !== null) {
            $callback();
        }
        if ($this->lookupsToTimeOut > 0) {
            $this->lookupsToTimeOut--;

            throw new BrokerUnavailableException('The broker did not answer the instrument lookup in time.');
        }

        return $this->listings[self::keyOf($instrument->symbol(), $instrument->mic()->code())] ?? null;
    }

    public function submitOrder(OrderSubmission $submission): BrokerOrderId
    {
        throw new BrokerUnavailableException('The deterministic broker gateway does not accept orders yet.');
    }

    /**
     * Fills every order for the instrument completely when the broker next reports its fills.
     */
    public function fillCompletely(string $symbol): void {}

    /**
     * Reports the fills of the orders it accepted through the command bus, as the broker does.
     */
    public function deliverFills(CommandBusInterface $commandBus): void {}

    /**
     * Every submission the gateway received, a repeated one included, in the order of receipt.
     *
     * @return list<OrderSubmission>
     */
    public function submissions(): array
    {
        return [];
    }

    private static function keyOf(string $symbol, string $mic): string
    {
        return $symbol.'@'.$mic;
    }
}
