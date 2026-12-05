<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Application\TradeSignal\Command\CreateOrderForTradeSignal;

use Psr\Clock\ClockInterface;
use TradeManeuver\Trading\Application\Port\DomainEventBusInterface;
use TradeManeuver\Trading\Application\Workflow\TradeSignalEvaluation\EvaluationStep;
use TradeManeuver\Trading\Application\Workflow\TradeSignalEvaluation\EvaluationStepCompletion;
use TradeManeuver\Trading\Application\Workflow\TradeSignalEvaluation\TradeSignalEvaluationStoreInterface;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\Repository\Exception\InvestmentConfigurationDoesNotExistException;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\Repository\InvestmentConfigurationRepositoryInterface;
use TradeManeuver\Trading\Domain\Order\Repository\OrderRepositoryInterface;
use TradeManeuver\Trading\Domain\TradeSignal\Repository\TradeSignalRepositoryInterface;

/**
 * Creates the order of a trade signal that passed the instrument checks, or declines the trade signal when its order
 * amount cannot buy one unit. Either way only one aggregate changes in the command's transaction. The trade signal
 * stays locked during the step, and the uniqueness constraint on the trade signal of an order backs up the lock.
 */
final readonly class CreateOrderForTradeSignalCommandHandler
{
    public function __construct(
        private TradeSignalRepositoryInterface $tradeSignals,
        private InvestmentConfigurationRepositoryInterface $investmentConfigurations,
        private OrderRepositoryInterface $orders,
        private TradeSignalEvaluationStoreInterface $evaluationStore,
        private EvaluationStepCompletion $stepCompletion,
        private DomainEventBusInterface $domainEventBus,
        private ClockInterface $clock,
    ) {}

    /**
     * @throws InvestmentConfigurationDoesNotExistException
     */
    public function handle(CreateOrderForTradeSignalCommand $command): void
    {
        $id = $command->tradeSignalId;
        $tradeSignal = $this->tradeSignals->getLocked($id);
        $progress = $this->evaluationStore->progressOf($id);
        if (! $tradeSignal->awaitsEvaluation() || $progress->hasPassed(EvaluationStep::OrderCreation)) {
            // The trade signal has a signal outcome, or a run of the job created its order before.
            return;
        }

        $reference = $tradeSignal->investmentConfigurationRef();
        $investmentConfiguration = $this->investmentConfigurations->findByReference($reference)
            ?? throw InvestmentConfigurationDoesNotExistException::withReference($reference);
        $order = $tradeSignal->createOrder(
            $this->orders->nextIdentity(),
            $investmentConfiguration->id(),
            $investmentConfiguration->orderSettings(),
            $this->tradeSignals->nextOutcomeIdentity(),
            $this->clock->now(),
        );
        if ($order === null) {
            $this->stepCompletion->complete($tradeSignal, $progress, EvaluationStep::OrderCreation, $command->auditContext());

            return;
        }

        $this->orders->add($order);
        $this->domainEventBus->dispatch($command->auditContext(), ...$order->releaseEvents());
        $progress->pass(EvaluationStep::OrderCreation, $this->clock->now());
        $this->evaluationStore->save($progress);
    }
}
