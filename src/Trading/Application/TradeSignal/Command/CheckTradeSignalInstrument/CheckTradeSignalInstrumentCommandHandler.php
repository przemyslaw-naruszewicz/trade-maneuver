<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Application\TradeSignal\Command\CheckTradeSignalInstrument;

use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use TradeManeuver\Trading\Application\Workflow\TradeSignalEvaluation\EvaluationStep;
use TradeManeuver\Trading\Application\Workflow\TradeSignalEvaluation\EvaluationStepCompletion;
use TradeManeuver\Trading\Application\Workflow\TradeSignalEvaluation\TradeSignalEvaluationStoreInterface;
use TradeManeuver\Trading\Domain\DomainEventRecorderInterface;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\Repository\Exception\InvestmentConfigurationDoesNotExistException;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\Repository\InvestmentConfigurationRepositoryInterface;
use TradeManeuver\Trading\Domain\TradeSignal\Repository\TradeSignalRepositoryInterface;

/**
 * Checks the instrument of a trade signal against the investment configuration's currency and the broker's listing,
 * unless a concurrent run passed this step first. The trade signal stays locked during the step.
 */
final readonly class CheckTradeSignalInstrumentCommandHandler
{
    public function __construct(
        private TradeSignalRepositoryInterface $tradeSignals,
        private InvestmentConfigurationRepositoryInterface $investmentConfigurations,
        private TradeSignalEvaluationStoreInterface $evaluationStore,
        private EvaluationStepCompletion $stepCompletion,
        private DomainEventRecorderInterface $recorder,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {}

    /**
     * @throws InvestmentConfigurationDoesNotExistException
     */
    public function handle(CheckTradeSignalInstrumentCommand $command): void
    {
        $id = $command->tradeSignalId;
        $tradeSignal = $this->tradeSignals->getLocked($id);
        $progress = $this->evaluationStore->progressOf($id);
        if (! $tradeSignal->awaitsEvaluation() || $progress->hasPassed(EvaluationStep::InstrumentChecks)) {
            // A concurrent run of the job finished this step first.
            return;
        }

        $reference = $tradeSignal->investmentConfigurationRef();
        $investmentConfiguration = $this->investmentConfigurations->findByReference($reference)
            ?? throw InvestmentConfigurationDoesNotExistException::withReference($reference);
        $tradeSignal->checkInstrument(
            $command->listing,
            $investmentConfiguration->currency(),
            $this->tradeSignals->nextOutcomeIdentity(),
            $this->clock->now(),
            $this->recorder,
        );
        $this->stepCompletion->complete($tradeSignal, $progress, EvaluationStep::InstrumentChecks);
        if ($tradeSignal->awaitsEvaluation()) {
            $this->logger->info('A trade signal passed the instrument checks and awaits order creation.', ['signalId' => $id->toString()]);
        }
    }
}
