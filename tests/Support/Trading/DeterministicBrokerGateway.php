<?php

declare(strict_types=1);

namespace Tests\Support\Trading;

use Brick\Money\Currency;
use TradeManeuver\Trading\Application\Order\Command\RecordOrderCancellation\RecordOrderCancellationCommand;
use TradeManeuver\Trading\Application\Order\Command\RecordOrderFill\RecordOrderFillCommand;
use TradeManeuver\Trading\Application\Port\BrokerGatewayInterface;
use TradeManeuver\Trading\Application\Port\CommandBusInterface;
use TradeManeuver\Trading\Application\Port\Exception\BrokerUnavailableException;
use TradeManeuver\Trading\Domain\Order\ValueObject\BrokerOrderId;
use TradeManeuver\Trading\Domain\Order\ValueObject\ClientOrderId;
use TradeManeuver\Trading\Domain\Order\ValueObject\ExecutedQuantity;
use TradeManeuver\Trading\Domain\Order\ValueObject\OrderRejection;
use TradeManeuver\Trading\Domain\Order\ValueObject\OrderStatusAtBroker;
use TradeManeuver\Trading\Domain\Order\ValueObject\OrderSubmission;
use TradeManeuver\Trading\Domain\TradeSignal\ValueObject\Instrument;
use TradeManeuver\Trading\Domain\TradeSignal\ValueObject\InstrumentListing;

/**
 * The broker gateway that tests script: it knows only the instruments a test lists, fails the lookups, submissions,
 * and cancellation requests a test asks it to fail, rejects the orders of the instruments a test names, reports the
 * fills of the orders of the instruments a test names, completely or in parts, and confirms the cancellations it was
 * asked for.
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

    /** @var array<string, list<int>> fill quantities by symbol */
    private array $partsBySymbol = [];

    /** @var array<string, int> by client order identity */
    private array $reportsOfPartialFills = [];

    /** @var array<string, OrderRejection> by symbol */
    private array $rejectionsBySymbol = [];

    /** @var array<string, int> the executed quantity reported so far, by client order identity */
    private array $reportedQuantities = [];

    /** @var list<ClientOrderId> */
    private array $cancellationRequests = [];

    private int $cancellationsToTimeOut = 0;

    /** @var array<string, true> the orders whose cancellation was requested, by client order identity */
    private array $requestedCancellations = [];

    /** @var array<string, true> the orders whose remainder is cancelled, by client order identity */
    private array $cancelledOrders = [];

    /** @var array<string, OrderRejection> by client order identity */
    private array $rejectedOrders = [];

    /** @var array<string, int> the units executed as soon as an order is accepted, by symbol */
    private array $executedOnAcceptanceBySymbol = [];

    /** @var list<ClientOrderId> */
    private array $statusQueries = [];

    private int $statusQueriesToTimeOut = 0;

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
            $this->rejectedOrders[$submission->clientOrderId->toString()] = $rejection;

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
    public function fillInParts(string $symbol, int ...$parts): void
    {
        $this->partsBySymbol[$symbol] = array_values($parts);
    }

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
     * Reports the fills of the orders it accepted through the command bus, as the broker does, with each order's
     * executed quantity so far. An order filled completely is reported again at each call, as a broker that repeats a
     * report does. An order filled in parts is reported with one more part at each call, and with all of them once
     * every part is reported. An order whose remainder is cancelled gets no more fills.
     */
    public function deliverFills(CommandBusInterface $commandBus): void
    {
        foreach ($this->acceptedOrders as $clientOrderId => $order) {
            if (isset($this->cancelledOrders[$clientOrderId])) {
                continue;
            }
            $submission = $order['submission'];
            $symbol = $submission->instrument->symbol();
            if (isset($this->symbolsFilledCompletely[$symbol])) {
                $this->reportFill($commandBus, $submission, $submission->quantity->units());
            } elseif (isset($this->partsBySymbol[$symbol])) {
                $parts = $this->partsBySymbol[$symbol];
                $reported = min(($this->reportsOfPartialFills[$clientOrderId] ?? 0) + 1, count($parts));
                $this->reportsOfPartialFills[$clientOrderId] = $reported;
                $this->reportFill($commandBus, $submission, array_sum(array_slice($parts, 0, $reported)));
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

    public function timeOutNextCancellations(int $count): void
    {
        $this->cancellationsToTimeOut = $count;
    }

    /**
     * Records every cancellation request. A scripted timeout leaves the order as it is; otherwise the broker cancels
     * the remainder of the order when it next reports its cancellations, so fills reported before then still count.
     */
    public function cancelOrder(ClientOrderId $clientOrderId): void
    {
        $this->cancellationRequests[] = $clientOrderId;
        if ($this->cancellationsToTimeOut > 0) {
            $this->cancellationsToTimeOut--;

            throw new BrokerUnavailableException('The broker did not answer the cancellation request in time.');
        }
        $this->requestedCancellations[$clientOrderId->toString()] = true;
    }

    /**
     * Cancels the remainder of each accepted order whose cancellation was requested and that is not completely filled,
     * and confirms the cancellation through the command bus, as the broker does, with the quantity it executed for the
     * order in all. A request for an order filled completely or never accepted changes nothing. It confirms each
     * cancellation again at each call, as a broker that repeats a report does.
     */
    public function confirmCancellations(CommandBusInterface $commandBus): void
    {
        foreach (array_keys($this->requestedCancellations) as $clientOrderId) {
            $order = $this->acceptedOrders[$clientOrderId] ?? null;
            if ($order !== null && ($this->reportedQuantities[$clientOrderId] ?? 0) < $order['submission']->quantity->units()) {
                $this->cancelledOrders[$clientOrderId] = true;
            }
        }
        foreach (array_keys($this->cancelledOrders) as $clientOrderId) {
            $commandBus->dispatch(new RecordOrderCancellationCommand(
                $this->acceptedOrders[$clientOrderId]['submission']->clientOrderId,
                ExecutedQuantity::of($this->reportedQuantities[$clientOrderId] ?? 0),
            ));
        }
    }

    /**
     * Every cancellation request the gateway received, a repeated or failed one included, in the order of receipt.
     *
     * @return list<ClientOrderId>
     */
    public function cancellationRequests(): array
    {
        return $this->cancellationRequests;
    }

    public function timeOutNextStatusQueries(int $count): void
    {
        $this->statusQueriesToTimeOut = $count;
    }

    /**
     * Records every status query. A scripted timeout fails it; otherwise the answer is the status of the order the
     * gateway holds under the client order identity: rejected, cancelled, filled once its entire quantity is executed,
     * or open, each with the quantity executed for it; or unknown for an order it never accepted or rejected.
     */
    public function queryOrderStatus(ClientOrderId $clientOrderId): OrderStatusAtBroker
    {
        $this->statusQueries[] = $clientOrderId;
        if ($this->statusQueriesToTimeOut > 0) {
            $this->statusQueriesToTimeOut--;

            throw new BrokerUnavailableException('The broker did not answer the status query in time.');
        }
        $key = $clientOrderId->toString();
        $rejection = $this->rejectedOrders[$key] ?? null;
        if ($rejection !== null) {
            return OrderStatusAtBroker::rejected($rejection);
        }
        $order = $this->acceptedOrders[$key] ?? null;
        if ($order === null) {
            return OrderStatusAtBroker::unknown();
        }
        $executedQuantity = ExecutedQuantity::of($this->executedQuantityOf($key, $order['submission']));

        return match (true) {
            isset($this->cancelledOrders[$key]) => OrderStatusAtBroker::cancelled($order['brokerOrderId'], $executedQuantity),
            $executedQuantity->units() === $order['submission']->quantity->units() => OrderStatusAtBroker::filled($order['brokerOrderId'], $executedQuantity),
            default => OrderStatusAtBroker::open($order['brokerOrderId'], $executedQuantity),
        };
    }

    /**
     * Every status query the gateway received, a failed one included, in the order of receipt.
     *
     * @return list<ClientOrderId>
     */
    public function statusQueries(): array
    {
        return $this->statusQueries;
    }

    /**
     * The quantity executed for the order: what the broker executed when it accepted the order, or what it reported
     * since, whichever is larger.
     */
    private function executedQuantityOf(string $clientOrderId, OrderSubmission $submission): int
    {
        $executedOnAcceptance = $this->executedOnAcceptanceBySymbol[$submission->instrument->symbol()] ?? 0;

        return max($executedOnAcceptance, $this->reportedQuantities[$clientOrderId] ?? 0);
    }

    private function reportFill(CommandBusInterface $commandBus, OrderSubmission $submission, int $executedQuantity): void
    {
        $this->reportedQuantities[$submission->clientOrderId->toString()] = $executedQuantity;
        $commandBus->dispatch(new RecordOrderFillCommand($submission->clientOrderId, ExecutedQuantity::of($executedQuantity)));
    }

    private static function keyOf(string $symbol, string $mic): string
    {
        return $symbol.'@'.$mic;
    }
}
