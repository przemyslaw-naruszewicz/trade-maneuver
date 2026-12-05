<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Application\Workflow\TradeSignalEvaluation;

use LogicException;
use Psr\Clock\ClockInterface;
use TradeManeuver\Trading\Application\Audit\AuditContext;
use TradeManeuver\Trading\Application\Port\DomainEventBusInterface;
use TradeManeuver\Trading\Domain\TradeSignal\Event\TradeSignalDeclined;
use TradeManeuver\Trading\Domain\TradeSignal\Event\TradeSignalRejected;
use TradeManeuver\Trading\Domain\TradeSignal\Repository\TradeSignalRepositoryInterface;
use TradeManeuver\Trading\Domain\TradeSignal\TradeSignal;

/**
 * Completes an evaluation step in the step's transaction: saves the trade signal and dispatches its signal outcome,
 * or records the passed step.
 */
final readonly class EvaluationStepCompletion
{
    public function __construct(
        private TradeSignalRepositoryInterface $tradeSignals,
        private TradeSignalEvaluationStoreInterface $evaluations,
        private DomainEventBusInterface $domainEvents,
        private ClockInterface $clock,
    ) {}

    public function complete(TradeSignal $tradeSignal, TradeSignalEvaluationProgress $progress, EvaluationStep $step): void
    {
        $this->tradeSignals->save($tradeSignal);
        $events = $tradeSignal->releaseEvents();
        foreach ($events as $event) {
            if (! $event instanceof TradeSignalDeclined && ! $event instanceof TradeSignalRejected) {
                throw new LogicException(sprintf('An evaluation step records only signal outcomes, not %s.', $event::class));
            }
        }
        $this->domainEvents->dispatch(AuditContext::ofTradeManeuver(), ...$events);

        if ($tradeSignal->awaitsEvaluation()) {
            $progress->pass($step, $this->clock->now());
            $this->evaluations->save($progress);
        }
    }
}
