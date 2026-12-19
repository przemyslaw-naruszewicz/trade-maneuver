<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Infrastructure\Broker;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Throwable;
use TradeManeuver\Trading\Application\Order\Command\RecordOrderCancellation\RecordOrderCancellationCommand;
use TradeManeuver\Trading\Application\Order\Command\RecordOrderCancellationByBroker\RecordOrderCancellationByBrokerCommand;
use TradeManeuver\Trading\Application\Order\Command\RecordOrderFill\RecordOrderFillCommand;
use TradeManeuver\Trading\Application\Port\CommandBusInterface;
use TradeManeuver\Trading\Domain\Order\ValueObject\ClientOrderId;
use TradeManeuver\Trading\Domain\Order\ValueObject\ExecutedQuantity;

/**
 * The scheduled step of the simulated broker. It advances the open simulated orders according to their scripted
 * behavior, filling them at their limit price, then delivers each fill not yet delivered through the command bus, as
 * any broker gateway adapter does, with the order's executed quantity so far, and then reports each cancellation not
 * yet reported whose fills are all delivered, with the order's executed quantity in all: as a confirmation of the
 * cancellation Trade Maneuver requested, or as a cancellation the simulated broker made on its own. A fill or a
 * confirmation is marked delivered only after its command succeeds, so a failed delivery is repeated by the next
 * step, and a repeated step does not deliver it again. Should a step stop between the command and the mark, Trade
 * Maneuver counts what was delivered again only once.
 */
final readonly class SimulatedBrokerStep
{
    public const string OPEN = 'open';

    public const string CANCELLED = 'cancelled';

    public const string FILLED = 'filled';

    /**
     * The executed quantity that an order scripted to fill partly reaches at each step: 12 units at the first step and
     * 4 more at the second. Each fill leaves at least one unit open.
     */
    private const array PARTLY_FILLED_QUANTITIES = [12, 16];

    /**
     * The executed quantity that an order scripted to be cancelled after its fill reaches at its first step, capped so
     * that at least one unit stays open.
     */
    private const int QUANTITY_FILLED_BEFORE_CANCELLATION = 5;

    private const string TIME_FORMAT = 'Y-m-d H:i:s.uP';

    public function __construct(
        private ConnectionInterface $connection,
        private CommandBusInterface $commandBus,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {}

    public function advance(): void
    {
        $this->cancelOrdersScriptedToBeCancelledAfterTheirFill();
        $this->fillOrdersScriptedToFillCompletely();
        $this->fillOrdersScriptedToFillPartly();
        $this->fillOrdersScriptedToBeCancelledAfterTheirFill();
        $this->deliverFills();
        $this->deliverCancellations();
    }

    private function fillOrdersScriptedToFillCompletely(): void
    {
        $this->orders()
            ->where('status', self::OPEN)
            ->where(fn (Builder $orders) => $orders
                ->where('behavior', SimulatedOrderBehavior::FillCompletely->value)
                ->orWhere(fn (Builder $lost) => $lost
                    ->where('behavior', SimulatedOrderBehavior::LoseSubmissionResponse->value)
                    ->whereNotNull('found_by_status_query_at')))
            ->update([
                'status' => self::FILLED,
                'executed_quantity' => $this->connection->raw('quantity'),
                'fill_price' => $this->connection->raw('limit_price'),
                'filled_at' => $this->now(),
            ]);
    }

    private function fillOrdersScriptedToFillPartly(): void
    {
        $orders = $this->orders()
            ->where('status', self::OPEN)
            ->where('behavior', SimulatedOrderBehavior::FillPartly->value)
            ->orderBy('accepted_at')
            ->get(['broker_order_id', 'quantity', 'executed_quantity']);
        /** @var object{broker_order_id: string, quantity: int, executed_quantity: int} $order */
        foreach ($orders as $order) {
            $executedQuantity = $this->nextPartlyFilledQuantity($order->executed_quantity, $order->quantity);
            if ($executedQuantity === null) {
                continue;
            }
            $this->orders()->where('broker_order_id', $order->broker_order_id)->where('executed_quantity', $order->executed_quantity)->update([
                'executed_quantity' => $executedQuantity,
                'fill_price' => $this->connection->raw('limit_price'),
                'filled_at' => $this->now(),
            ]);
        }
    }

    /**
     * Fills each open order scripted to be cancelled after its fill that has had no step yet, capped so that at least
     * one unit stays open, and marks the step it had.
     */
    private function fillOrdersScriptedToBeCancelledAfterTheirFill(): void
    {
        $this->orders()
            ->where('status', self::OPEN)
            ->where('behavior', SimulatedOrderBehavior::FillPartlyThenCancel->value)
            ->whereNull('filled_at')
            ->update([
                'executed_quantity' => $this->connection->raw(sprintf('LEAST(%d, quantity - 1)', self::QUANTITY_FILLED_BEFORE_CANCELLATION)),
                'fill_price' => $this->connection->raw('CASE WHEN quantity > 1 THEN limit_price END'),
                'filled_at' => $this->now(),
            ]);
    }

    /**
     * Cancels on its own, outside Trade Maneuver, each open order scripted to be cancelled after its fill that had its
     * filling step.
     */
    private function cancelOrdersScriptedToBeCancelledAfterTheirFill(): void
    {
        $this->orders()
            ->where('status', self::OPEN)
            ->where('behavior', SimulatedOrderBehavior::FillPartlyThenCancel->value)
            ->whereNotNull('filled_at')
            ->update([
                'status' => self::CANCELLED,
                'cancelled_at' => $this->now(),
                'cancelled_on_its_own' => true,
            ]);
    }

    /**
     * The executed quantity that the next fill of a partly filling order reaches, or null when it fills no more.
     */
    private function nextPartlyFilledQuantity(int $executedQuantity, int $quantity): ?int
    {
        foreach (self::PARTLY_FILLED_QUANTITIES as $partlyFilledQuantity) {
            $next = min($partlyFilledQuantity, $quantity - 1);
            if ($next > $executedQuantity) {
                return $next;
            }
        }

        return null;
    }

    private function deliverFills(): void
    {
        $fills = $this->orders()
            ->whereColumn('executed_quantity', '>', 'delivered_quantity')
            ->orderBy('filled_at')
            ->get(['broker_order_id', 'client_order_id', 'executed_quantity']);
        /** @var object{broker_order_id: string, client_order_id: string, executed_quantity: int} $fill */
        foreach ($fills as $fill) {
            $clientOrderId = $fill->client_order_id;
            try {
                $this->commandBus->dispatch(new RecordOrderFillCommand(ClientOrderId::fromString($clientOrderId), ExecutedQuantity::of($fill->executed_quantity)));
            } catch (Throwable $exception) {
                // Any failure leaves the fill undelivered for the next step, so one fill does not stop the others.
                $this->logger->error('The simulated broker could not deliver a fill. The next step delivers it again.', [
                    'clientOrderId' => $clientOrderId,
                    'brokerOrderId' => $fill->broker_order_id,
                    'exception' => $exception,
                ]);

                continue;
            }
            $this->orders()->where('broker_order_id', $fill->broker_order_id)->update(['delivered_quantity' => $fill->executed_quantity]);
        }
    }

    private function deliverCancellations(): void
    {
        $cancellations = $this->orders()
            ->where('status', self::CANCELLED)
            ->whereNull('cancellation_delivered_at')
            ->whereColumn('delivered_quantity', 'executed_quantity')
            ->orderBy('cancelled_at')
            ->get(['broker_order_id', 'client_order_id', 'executed_quantity', 'cancelled_on_its_own']);
        /** @var object{broker_order_id: string, client_order_id: string, executed_quantity: int, cancelled_on_its_own: bool} $cancellation */
        foreach ($cancellations as $cancellation) {
            $clientOrderId = $cancellation->client_order_id;
            $reportedClientOrderId = ClientOrderId::fromString($clientOrderId);
            $executedQuantity = ExecutedQuantity::of($cancellation->executed_quantity);
            try {
                $this->commandBus->dispatch($cancellation->cancelled_on_its_own
                    ? new RecordOrderCancellationByBrokerCommand($reportedClientOrderId, $executedQuantity)
                    : new RecordOrderCancellationCommand($reportedClientOrderId, $executedQuantity));
            } catch (Throwable $exception) {
                // Any failure leaves the confirmation undelivered for the next step, so one does not stop the others.
                $this->logger->error('The simulated broker could not confirm a cancellation. The next step confirms it again.', [
                    'clientOrderId' => $clientOrderId,
                    'brokerOrderId' => $cancellation->broker_order_id,
                    'exception' => $exception,
                ]);

                continue;
            }
            $this->orders()->where('broker_order_id', $cancellation->broker_order_id)->update(['cancellation_delivered_at' => $this->now()]);
        }
    }

    private function orders(): Builder
    {
        return $this->connection->table('simulated_broker_orders');
    }

    private function now(): string
    {
        return $this->clock->now()->format(self::TIME_FORMAT);
    }
}
