<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Application\Workflow\TradeSignalEvaluation;

use TradeManeuver\Trading\Application\Port\BrokerGatewayInterface;
use TradeManeuver\Trading\Application\Port\CommandBusInterface;
use TradeManeuver\Trading\Application\Port\Exception\BrokerUnavailableException;
use TradeManeuver\Trading\Application\TradeSignal\Command\CheckTradeSignalInstrument\CheckTradeSignalInstrumentCommand;
use TradeManeuver\Trading\Application\TradeSignal\Command\CreateOrderForTradeSignal\CreateOrderForTradeSignalCommand;
use TradeManeuver\Trading\Application\TradeSignal\Command\EvaluateTradeSignalValidityAndDirection\EvaluateTradeSignalValidityAndDirectionCommand;
use TradeManeuver\Trading\Domain\TradeSignal\ValueObject\TradeSignalId;

/**
 * Evaluates an accepted trade signal after its intake commits, one command per step, each in its own transaction:
 * first signal validity and direction, then the instrument checks against the broker, then order creation. Each step
 * that a trade signal passes is recorded in the step's transaction, so a rerun continues with the first step not yet
 * passed. A signal outcome or an order commits with the work of its domain event handlers. Each step locks the trade
 * signal, so a job that runs twice, even concurrently, reaches one signal outcome or one order. A trade signal that
 * passes every step leads to an order awaiting approval.
 */
final readonly class TradeSignalEvaluationOrchestrator
{
    public function __construct(
        private CommandBusInterface $commandBus,
        private BrokerGatewayInterface $brokerGateway,
    ) {}

    /**
     * @throws BrokerUnavailableException when the instrument lookup fails; the job runs again later
     */
    public function evaluate(TradeSignalId $id): void
    {
        $instrument = $this->commandBus->dispatch(new EvaluateTradeSignalValidityAndDirectionCommand($id));
        if ($instrument !== null) {
            // The lookup runs between the steps, so no lock is held while the broker answers.
            $listing = $this->brokerGateway->lookUpInstrument($instrument);
            $this->commandBus->dispatch(new CheckTradeSignalInstrumentCommand($id, $listing));
        }

        $this->commandBus->dispatch(new CreateOrderForTradeSignalCommand($id));
    }
}
