<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Infrastructure\Broker;

use Brick\Money\Currency;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Psr\Clock\ClockInterface;
use TradeManeuver\Trading\Application\Port\BrokerGatewayInterface;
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
 * The simulated broker, the only broker Trade Maneuver uses. It knows only the fictional instruments of its catalogue,
 * `trading.simulated_broker.instruments`, holds no market prices, and uses no market data. An invalid catalogue entry
 * fails when the simulated broker is created.
 *
 * Its orders are in its own PostgreSQL tables, because the application, the queue worker, and the scheduler are
 * separate processes that must see the same simulated broker. It writes them on a connection of its own, so they commit
 * independently of Trading's transactions, as a remote system's writes would, and it reads no Trading table, so that
 * it can later move to a separate service. {@see SimulatedBrokerStep} fills its orders and delivers the fills and the
 * cancellations.
 */
final readonly class SimulatedBroker implements BrokerGatewayInterface
{
    /** The database connection of the simulated broker, a copy of the default one. */
    public const string CONNECTION = 'trading_simulated_broker';

    private const string TIME_FORMAT = 'Y-m-d H:i:s.uP';

    private const string REJECTED = 'rejected';

    private const string REJECTION_REASON = 'The simulated broker rejects every order for this instrument.';

    /** @var array<string, array<string, InstrumentListing>> listings by symbol, then exchange */
    private array $listings;

    /** @var array<string, array<string, SimulatedOrderBehavior>> scripted behaviors by symbol, then exchange */
    private array $behaviors;

    /**
     * @param  array<mixed>  $catalogue
     */
    public function __construct(
        array $catalogue,
        private ConnectionInterface $connection,
        private ClockInterface $clock,
    ) {
        $listings = [];
        $behaviors = [];
        foreach ($catalogue as $entry) {
            $entry = is_array($entry) ? $entry : [];
            $quoteCurrency = Currency::of(self::stringOf($entry, 'quote_currency'));
            $available = $entry['available'] ?? null;
            if (! is_bool($available)) {
                throw new InvalidArgumentException('Each entry in trading.simulated_broker.instruments needs a boolean "available".');
            }
            $symbol = self::stringOf($entry, 'symbol');
            $exchange = self::stringOf($entry, 'exchange');
            $listings[$symbol][$exchange] = $available ? InstrumentListing::available($quoteCurrency) : InstrumentListing::unavailable($quoteCurrency);
            $behavior = self::behaviorOf($entry);
            if ($behavior !== null) {
                $behaviors[$symbol][$exchange] = $behavior;
            }
        }
        $this->listings = $listings;
        $this->behaviors = $behaviors;
    }

    public function lookUpInstrument(Instrument $instrument): ?InstrumentListing
    {
        return $this->listings[$instrument->symbol()][$instrument->mic()->code()] ?? null;
    }

    /**
     * Accepts the order as open, with the scripted behavior of its instrument; an order for an instrument without one
     * stays open. An instrument scripted to reject its orders gets its order recorded as rejected and returns the
     * order rejection. A repeated submission with the same client order identity creates no second simulated order and
     * returns the result of the first.
     *
     * @throws BrokerUnavailableException when the simulated broker cannot record the order
     */
    public function submitOrder(OrderSubmission $submission): BrokerOrderId|OrderRejection
    {
        $clientOrderId = $submission->clientOrderId->toString();
        $instrument = $submission->instrument;
        $behavior = $this->behaviors[$instrument->symbol()][$instrument->mic()->code()] ?? null;
        try {
            $this->orders()->insertOrIgnore([
                'broker_order_id' => Str::uuid7()->toString(),
                'client_order_id' => $clientOrderId,
                'brokerage_account' => $submission->brokerageAccount->identifier(),
                'instrument_symbol' => $instrument->symbol(),
                'instrument_exchange' => $instrument->mic()->code(),
                'direction' => $submission->direction->value,
                'quantity' => $submission->quantity->units(),
                'limit_price' => $submission->limitPrice->amount(),
                'currency' => $submission->limitPrice->currencyCode(),
                'behavior' => $behavior?->value,
                'status' => $behavior === SimulatedOrderBehavior::Reject ? self::REJECTED : SimulatedBrokerStep::OPEN,
                'accepted_at' => $this->clock->now()->format(self::TIME_FORMAT),
            ]);
            /** @var object{broker_order_id: string, status: string} $order */
            $order = $this->orders()->where('client_order_id', $clientOrderId)->sole(['broker_order_id', 'status']);
        } catch (QueryException $exception) {
            throw new BrokerUnavailableException('The simulated broker could not record the order.', previous: $exception);
        }
        if ($behavior === SimulatedOrderBehavior::LoseSubmissionResponse) {
            throw new BrokerUnavailableException('The response of the simulated broker to the submission was lost.');
        }
        if ($order->status === self::REJECTED) {
            return new OrderRejection(self::REJECTION_REASON);
        }

        return new BrokerOrderId($order->broker_order_id);
    }

    /**
     * Cancels the remainder of the order at once if it is open; its next step confirms the cancellation. A request for
     * an order that is no longer open, such as one already cancelled or filled completely, or for an order it does not
     * hold, changes nothing.
     *
     * @throws BrokerUnavailableException when the simulated broker cannot record the cancellation
     */
    public function cancelOrder(ClientOrderId $clientOrderId): void
    {
        try {
            $this->orders()->where('client_order_id', $clientOrderId->toString())->where('status', SimulatedBrokerStep::OPEN)->update([
                'status' => SimulatedBrokerStep::CANCELLED,
                'cancelled_at' => $this->clock->now()->format(self::TIME_FORMAT),
            ]);
        } catch (QueryException $exception) {
            throw new BrokerUnavailableException('The simulated broker could not record the cancellation.', previous: $exception);
        }
    }

    /**
     * Answers with the status of the simulated order and the quantity executed for it, which includes fills that its
     * step has not delivered yet; an order it does not hold is unknown to it. It marks the order found, which lets an
     * order whose submission response it lost fill.
     *
     * @throws BrokerUnavailableException when the simulated broker cannot read its orders
     */
    public function queryOrderStatus(ClientOrderId $clientOrderId): OrderStatusAtBroker
    {
        try {
            $this->orders()->where('client_order_id', $clientOrderId->toString())->whereNull('found_by_status_query_at')->update([
                'found_by_status_query_at' => $this->clock->now()->format(self::TIME_FORMAT),
            ]);
            /** @var object{broker_order_id: string, status: string, executed_quantity: int}|null $order */
            $order = $this->orders()->where('client_order_id', $clientOrderId->toString())->first(['broker_order_id', 'status', 'executed_quantity']);
        } catch (QueryException $exception) {
            throw new BrokerUnavailableException('The simulated broker could not answer the status query.', previous: $exception);
        }
        if ($order === null) {
            return OrderStatusAtBroker::unknown();
        }
        if ($order->status === self::REJECTED) {
            return OrderStatusAtBroker::rejected(new OrderRejection(self::REJECTION_REASON));
        }
        $brokerOrderId = new BrokerOrderId($order->broker_order_id);
        $executedQuantity = ExecutedQuantity::of($order->executed_quantity);

        return match ($order->status) {
            SimulatedBrokerStep::FILLED => OrderStatusAtBroker::filled($brokerOrderId, $executedQuantity),
            SimulatedBrokerStep::CANCELLED => OrderStatusAtBroker::cancelled($brokerOrderId, $executedQuantity),
            default => OrderStatusAtBroker::open($brokerOrderId, $executedQuantity),
        };
    }

    private function orders(): Builder
    {
        return $this->connection->table('simulated_broker_orders');
    }

    /**
     * @param  array<mixed>  $entry
     */
    private static function behaviorOf(array $entry): ?SimulatedOrderBehavior
    {
        if (! array_key_exists('behavior', $entry)) {
            return null;
        }
        $behavior = is_string($entry['behavior']) ? SimulatedOrderBehavior::tryFrom($entry['behavior']) : null;
        if ($behavior === null) {
            throw new InvalidArgumentException(sprintf(
                'The "behavior" of an entry in trading.simulated_broker.instruments must be one of: %s.',
                implode(', ', array_column(SimulatedOrderBehavior::cases(), 'value')),
            ));
        }

        return $behavior;
    }

    /**
     * @param  array<mixed>  $entry
     */
    private static function stringOf(array $entry, string $key): string
    {
        $value = $entry[$key] ?? null;
        if (! is_string($value) || $value === '') {
            throw new InvalidArgumentException(sprintf('Each entry in trading.simulated_broker.instruments needs a non-empty string "%s".', $key));
        }

        return $value;
    }
}
