<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Application\Workflow\TradeSignalEvaluation;

use Psr\Clock\ClockInterface;
use TradeManeuver\Trading\Domain\TradeSignal\Repository\TradeSignalRepositoryInterface;
use TradeManeuver\Trading\Domain\TradeSignal\TradeSignal;

/**
 * Completes an evaluation step in the step's transaction: saves the trade signal, whose signal outcome the command bus
 * then dispatches, or records the passed step.
 */
final readonly class EvaluationStepCompletion
{
    public function __construct(
        private TradeSignalRepositoryInterface $tradeSignals,
        private TradeSignalEvaluationStoreInterface $evaluationStore,
        private ClockInterface $clock,
    ) {}

    public function complete(TradeSignal $tradeSignal, TradeSignalEvaluationProgress $progress, EvaluationStep $step): void
    {
        $this->tradeSignals->save($tradeSignal);

        if ($tradeSignal->awaitsEvaluation()) {
            $progress->pass($step, $this->clock->now());
            $this->evaluationStore->save($progress);
        }
    }
}
