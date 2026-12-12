<?php

declare(strict_types=1);

namespace Tests\Support\Trading;

use Brick\Money\Currency;
use TradeManeuver\Trading\Application\Order\Command\RecordOrderFill\RecordOrderFillCommand;
use TradeManeuver\Trading\Application\Port\BrokerGatewayInterface;
use TradeManeuver\Trading\Application\Port\CommandBusInterface;
use TradeManeuver\Trading\Application\Port\Exception\BrokerUnavailableException;
use TradeManeuver\Trading\Domain\Order\ValueObject\BrokerOrderId;
use TradeManeuver\Trading\Domain\Order\ValueObject\ExecutedQuantity;
use TradeManeuver\Trading\Domain\Order\ValueObject\OrderRejection;
use TradeManeuver\Trading\Domain\Order\ValueObject\OrderSubmission;
use TradeManeuver\Trading\Domain\TradeSignal\ValueObject\Instrument;
use TradeManeuver\Trading\Domain\TradeSignal\ValueObject\InstrumentListing;

/**
 * The broker gateway that tests script: it knows only the instruments a test lists, fails the lookups and submissions
 * a test asks it to fail, rejects the orders of the instruments a test names, and reports a fill of the entire quantity
 * for the orders of the instruments a test names.
 */
final class DeterministicBrokerGateway implements BrokerGatewayInterface
{
    /** @var array<string, InstrumentListing> listings by symbol and MIC */
    private array $listings = [];

    private int $lookupsToTimeOut = 0;

    private int $lookups = 0;

    /** @var list<OrderSubmission> */
    private array $submissions = [];

    /** @var array<string, array{brokerOrderId: BrokerOrderId, submission: OrderSubmission}> by client order identity */
    private array $acceptedOrders = [];

    private int $submissionsToTimeOut = 0;

    /** @var array<string, true> by symbol */
    private array $symbolsFilledCompletely = [];

    /** @var array<string, OrderRejection> by symbol */
    private array $rejectionsBySymbol = [];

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

    public function timeOutNextSubmissions(int $count): void
    {
        $this->submissionsToTimeOut = $count;
    }

    /**
     * Records every submission. A scripted timeout leaves the order unaccepted, and an order for an instrument whose
     * orders the test rejects is rejected; otherwise the order is accepted once for its client order identity, with the
     * broker order identity DEMO-BROKER-ORDER-1 for the first, and so on.
     */
    public function submitOrder(OrderSubmission $submission): BrokerOrderId|OrderRejection
    {
        $this->submissions[] = $submission;
        if ($this->submissionsToTimeOut > 0) {
            $this->submissionsToTimeOut--;

            throw new BrokerUnavailableException('The broker did not answer the submission in time.');
        }
        $rejection = $this->rejectionsBySymbol[$submission->instrument->symbol()] ?? null;
        if ($rejection !== null) {
            return $rejection;
        }
        $clientOrderId = $submission->clientOrderId->toString();
        $this->acceptedOrders[$clientOrderId] ??= [
            'brokerOrderId' => new BrokerOrderId(sprintf('DEMO-BROKER-ORDER-%d', count($this->acceptedOrders) + 1)),
            'submission' => $submission,
        ];

        return $this->acceptedOrders[$clientOrderId]['brokerOrderId'];
    }

    /**
     * Fills every order for the instrument in parts, one part each time the broker next reports its fills.
     */
    public function fillInParts(string $symbol, int ...$parts): void {}

    /**
     * Rejects every order for the instrument with the reason given.
     */
    public function rejectOrders(string $symbol, string $reason = 'The broker rejects every order for the instrument.'): void
    {
        $this->rejectionsBySymbol[$symbol] = new OrderRejection($reason);
    }

    /**
     * Fills every order for the instrument completely when the broker next reports its fills.
     */
    public function fillCompletely(string $symbol): void
    {
        $this->symbolsFilledCompletely[$symbol] = true;
    }

    /**
     * Reports the fills of the orders it accepted through the command bus, as the broker does. Each call reports them
     * again, as a broker that repeats a report does.
     */
    public function deliverFills(CommandBusInterface $commandBus): void
    {
        foreach ($this->acceptedOrders as $order) {
            $submission = $order['submission'];
            if (isset($this->symbolsFilledCompletely[$submission->instrument->symbol()])) {
                $commandBus->dispatch(new RecordOrderFillCommand($submission->clientOrderId, ExecutedQuantity::of($submission->quantity->units())));
            }
        }
    }

    /**
     * Every submission the gateway received, a repeated one included, in the order of receipt.
     *
     * @return list<OrderSubmission>
     */
    public function submissions(): array
    {
        return $this->submissions;
    }

    private static function keyOf(string $symbol, string $mic): string
    {
        return $symbol.'@'.$mic;
    }
}
