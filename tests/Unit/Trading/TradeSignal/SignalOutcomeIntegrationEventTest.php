<?php

declare(strict_types=1);

namespace Tests\Unit\Trading\TradeSignal;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Trading\TradeSignal\Support\TradeSignalBuilder;
use TradeManeuver\Trading\Application\IntegrationEvent\SignalOutcomeIntegrationEvent;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\ValueObject\AnalyticsApplicationId;
use TradeManeuver\Trading\Domain\Order\ValueObject\ExecutedQuantity;
use TradeManeuver\Trading\Domain\TradeSignal\Enum\DeclineReason;
use TradeManeuver\Trading\Domain\TradeSignal\ValueObject\SignalOutcome;
use TradeManeuver\Trading\Domain\TradeSignal\ValueObject\SignalOutcomeId;
use TradeManeuver\Trading\Domain\TradeSignal\ValueObject\TradeSignalId;

final class SignalOutcomeIntegrationEventTest extends TestCase
{
    public function test_a_signal_rejection_becomes_the_outcome_message_schema(): void
    {
        $outcome = SignalOutcome::rejection(
            new SignalOutcomeId(TradeSignalBuilder::OUTCOME_ID),
            TradeSignalBuilder::violations(),
            new DateTimeImmutable('2026-11-07T10:30:00.25+01:00'),
        );

        $event = SignalOutcomeIntegrationEvent::of(new TradeSignalId(TradeSignalBuilder::ID), $outcome, new AnalyticsApplicationId('demo-analytics'));

        $this->assertSame('demo-analytics', $event->recipient);
        $this->assertSame([
            'id' => TradeSignalBuilder::OUTCOME_ID,
            'source' => 'trade-maneuver',
            'type' => 'tm.signal-outcome.v1',
            'time' => '2026-11-07T09:30:00.250000Z',
            'signalId' => TradeSignalBuilder::ID,
            'outcome' => 'SignalRejected',
            'violations' => [
                ['field' => 'instrument.mic', 'message' => 'The exchange code must have the MIC format: four upper-case letters or digits.'],
                ['field' => 'confidence', 'message' => 'The confidence must be a decimal string from 0 to 1, such as 0.85.'],
            ],
        ], $event->payload());
    }

    public function test_a_signal_decline_becomes_the_outcome_message_schema_with_its_reason_and_no_violations(): void
    {
        $outcome = SignalOutcome::decline(
            new SignalOutcomeId(TradeSignalBuilder::OUTCOME_ID),
            DeclineReason::UnsupportedDirection,
            new DateTimeImmutable('2026-11-09T11:00:00.5+01:00'),
        );

        $event = SignalOutcomeIntegrationEvent::of(new TradeSignalId(TradeSignalBuilder::ID), $outcome, new AnalyticsApplicationId('demo-analytics'));

        $this->assertSame('demo-analytics', $event->recipient);
        $this->assertSame([
            'id' => TradeSignalBuilder::OUTCOME_ID,
            'source' => 'trade-maneuver',
            'type' => 'tm.signal-outcome.v1',
            'time' => '2026-11-09T10:00:00.500000Z',
            'signalId' => TradeSignalBuilder::ID,
            'outcome' => 'SignalDeclined',
            'reason' => 'UnsupportedDirection',
        ], $event->payload());
    }

    public function test_an_order_fill_becomes_the_outcome_message_schema_with_its_executed_quantity_and_no_reason(): void
    {
        $outcome = SignalOutcome::orderFilled(
            new SignalOutcomeId(TradeSignalBuilder::OUTCOME_ID),
            ExecutedQuantity::of(19),
            new DateTimeImmutable('2026-11-09T11:05:00.25Z'),
        );

        $event = SignalOutcomeIntegrationEvent::of(new TradeSignalId(TradeSignalBuilder::ID), $outcome, new AnalyticsApplicationId('demo-analytics'));

        $this->assertSame([
            'id' => TradeSignalBuilder::OUTCOME_ID,
            'source' => 'trade-maneuver',
            'type' => 'tm.signal-outcome.v1',
            'time' => '2026-11-09T11:05:00.250000Z',
            'signalId' => TradeSignalBuilder::ID,
            'outcome' => 'OrderFilled',
            'executedQuantity' => 19,
        ], $event->payload());
    }

    public function test_an_order_expiry_with_no_fill_becomes_the_outcome_message_schema_with_the_executed_quantity_zero(): void
    {
        $outcome = SignalOutcome::orderExpired(
            new SignalOutcomeId(TradeSignalBuilder::OUTCOME_ID),
            ExecutedQuantity::none(),
            new DateTimeImmutable('2026-11-10T16:00:05.25Z'),
        );

        $event = SignalOutcomeIntegrationEvent::of(new TradeSignalId(TradeSignalBuilder::ID), $outcome, new AnalyticsApplicationId('demo-analytics'));

        $this->assertSame([
            'id' => TradeSignalBuilder::OUTCOME_ID,
            'source' => 'trade-maneuver',
            'type' => 'tm.signal-outcome.v1',
            'time' => '2026-11-10T16:00:05.250000Z',
            'signalId' => TradeSignalBuilder::ID,
            'outcome' => 'OrderExpired',
            'executedQuantity' => 0,
        ], $event->payload());
    }

    public function test_an_order_rejection_becomes_the_outcome_message_schema_without_an_executed_quantity(): void
    {
        $outcome = SignalOutcome::orderRejected(new SignalOutcomeId(TradeSignalBuilder::OUTCOME_ID), new DateTimeImmutable('2026-11-09T11:00:02.5Z'));

        $event = SignalOutcomeIntegrationEvent::of(new TradeSignalId(TradeSignalBuilder::ID), $outcome, new AnalyticsApplicationId('demo-analytics'));

        $this->assertSame([
            'id' => TradeSignalBuilder::OUTCOME_ID,
            'source' => 'trade-maneuver',
            'type' => 'tm.signal-outcome.v1',
            'time' => '2026-11-09T11:00:02.500000Z',
            'signalId' => TradeSignalBuilder::ID,
            'outcome' => 'OrderRejected',
        ], $event->payload());
    }
}
