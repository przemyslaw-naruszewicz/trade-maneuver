<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Application\TradeSignal\Command\EvaluateTradeSignalValidityAndDirection;

use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use TradeManeuver\Trading\Application\Workflow\TradeSignalEvaluation\EvaluationStep;
use TradeManeuver\Trading\Application\Workflow\TradeSignalEvaluation\EvaluationStepCompletion;
use TradeManeuver\Trading\Application\Workflow\TradeSignalEvaluation\TradeSignalEvaluationStoreInterface;
use TradeManeuver\Trading\Domain\DomainEventRecorderInterface;
use TradeManeuver\Trading\Domain\TradeSignal\Repository\TradeSignalRepositoryInterface;
use TradeManeuver\Trading\Domain\TradeSignal\ValueObject\Instrument;

/**
 * Evaluates the validity and direction of a trade signal that awaits evaluation, unless an earlier run passed this
 * step. The trade signal stays locked during the step.
 */
final readonly class EvaluateTradeSignalValidityAndDirectionCommandHandler
{
    public function __construct(
        private TradeSignalRepositoryInterface $tradeSignals,
        private TradeSignalEvaluationStoreInterface $evaluationStore,
        private EvaluationStepCompletion $stepCompletion,
        private DomainEventRecorderInterface $recorder,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {}

    /**
     * @return Instrument|null the instrument to look up, or null when the instrument checks do not run
     */
    public function handle(EvaluateTradeSignalValidityAndDirectionCommand $command): ?Instrument
    {
        $id = $command->tradeSignalId;
        $tradeSignal = $this->tradeSignals->getLocked($id);
        if (! $tradeSignal->awaitsEvaluation()) {
            // The job ran before, or the trade signal was rejected at intake.
            $this->logger->info('A trade signal already has a signal outcome, so it is not evaluated again.', ['signalId' => $id->toString()]);

            return null;
        }

        $progress = $this->evaluationStore->progressOf($id);
        if (! $progress->hasPassed(EvaluationStep::ValidityAndDirection)) {
            $tradeSignal->evaluateValidityAndDirection($this->tradeSignals->nextOutcomeIdentity(), $this->clock->now(), $this->recorder);
            $this->stepCompletion->complete($tradeSignal, $progress, EvaluationStep::ValidityAndDirection);
        }

        if (! $tradeSignal->awaitsEvaluation() || $progress->hasPassed(EvaluationStep::InstrumentChecks)) {
            return null;
        }

        return $tradeSignal->instrument();
    }
}
