<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Application\TradeSignal\Command\RecordSignalOutcome;

use LogicException;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use TradeManeuver\Trading\Application\Port\DomainEventBusInterface;
use TradeManeuver\Trading\Domain\Order\Repository\OrderRepositoryInterface;
use TradeManeuver\Trading\Domain\TradeSignal\Event\TradeSignalDeclined;
use TradeManeuver\Trading\Domain\TradeSignal\Repository\TradeSignalRepositoryInterface;

/**
 * Records the signal outcome of an order's trade signal after the order reached a terminal status. The order's
 * terminal status and this command commit in separate transactions, one aggregate each: the transaction that ends the
 * order queues this command, so it runs after a crash between the two. The trade signal stays locked during the
 * command, and a trade signal that already has its signal outcome is skipped, so a command that runs twice records
 * one outcome.
 */
final readonly class RecordSignalOutcomeCommandHandler
{
    public function __construct(
        private OrderRepositoryInterface $orders,
        private TradeSignalRepositoryInterface $tradeSignals,
        private DomainEventBusInterface $domainEventBus,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {}

    public function handle(RecordSignalOutcomeCommand $command): void
    {
        $orderId = $command->orderId;
        $order = $this->orders->get($orderId);
        $tradeSignal = $this->tradeSignals->getLocked($order->tradeSignalId());
        if ($tradeSignal->outcome() !== null) {
            // An earlier run of the command recorded it.
            $this->logger->info('The trade signal of an ended order already has its signal outcome.', ['orderId' => $orderId->toString(), 'signalId' => $order->tradeSignalId()->toString()]);

            return;
        }

        // The trade signal refuses an order status that is not terminal.
        $tradeSignal->endAfterOrder($order->status(), $this->tradeSignals->nextOutcomeIdentity(), $this->clock->now());
        $this->tradeSignals->save($tradeSignal);
        $events = $tradeSignal->releaseEvents();
        foreach ($events as $event) {
            if (! $event instanceof TradeSignalDeclined) {
                throw new LogicException(sprintf('The end of an order declines its trade signal and records nothing else, not %s.', $event::class));
            }
        }
        $this->domainEventBus->dispatch($command->auditContext(), ...$events);
    }
}
