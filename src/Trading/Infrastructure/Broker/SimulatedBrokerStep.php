<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Infrastructure\Broker;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Throwable;
use TradeManeuver\Trading\Application\Order\Command\RecordOrderFill\RecordOrderFillCommand;
use TradeManeuver\Trading\Application\Port\CommandBusInterface;
use TradeManeuver\Trading\Domain\Order\ValueObject\ClientOrderId;
use TradeManeuver\Trading\Domain\Order\ValueObject\ExecutedQuantity;

/**
 * The scheduled step of the simulated broker. It advances the open simulated orders according to their scripted
 * behavior, filling them at their limit price, then delivers each fill not yet delivered through the command bus, as
 * any broker gateway adapter does. A fill is marked delivered only after its command succeeds, so a failed delivery is
 * repeated by the next step, and a repeated step does not deliver a fill again. Should a step stop between the command
 * and the mark, Trade Maneuver counts the fill delivered again only once.
 */
final readonly class SimulatedBrokerStep
{
    public const string OPEN = 'open';

    private const string FILLED = 'filled';

    private const string TIME_FORMAT = 'Y-m-d H:i:s.uP';

    public function __construct(
        private ConnectionInterface $connection,
        private CommandBusInterface $commandBus,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {}

    public function advance(): void
    {
        $this->fillOrdersScriptedToFillCompletely();
        $this->deliverFills();
    }

    private function fillOrdersScriptedToFillCompletely(): void
    {
        $this->orders()
            ->where('status', self::OPEN)
            ->where('behavior', SimulatedOrderBehavior::FillCompletely->value)
            ->update([
                'status' => self::FILLED,
                'executed_quantity' => $this->connection->raw('quantity'),
                'fill_price' => $this->connection->raw('limit_price'),
                'filled_at' => $this->now(),
            ]);
    }

    private function deliverFills(): void
    {
        $fills = $this->orders()
            ->where('status', self::FILLED)
            ->whereNull('fill_delivered_at')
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
            $this->orders()->where('broker_order_id', $fill->broker_order_id)->update(['fill_delivered_at' => $this->now()]);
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
