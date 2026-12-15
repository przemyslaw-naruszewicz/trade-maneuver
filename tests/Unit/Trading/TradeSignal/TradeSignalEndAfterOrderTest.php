<?php

declare(strict_types=1);

namespace Tests\Unit\Trading\TradeSignal;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Trading\Support\TestDomainEventRecorder;
use Tests\Unit\Trading\TradeSignal\Support\TradeSignalBuilder;
use TradeManeuver\Trading\Domain\Order\Enum\OrderStatus;
use TradeManeuver\Trading\Domain\Order\ValueObject\ExecutedQuantity;
use TradeManeuver\Trading\Domain\TradeSignal\Enum\DeclineReason;
use TradeManeuver\Trading\Domain\TradeSignal\Enum\SignalOutcomeType;
use TradeManeuver\Trading\Domain\TradeSignal\Event\TradeSignalDeclined;
use TradeManeuver\Trading\Domain\TradeSignal\Event\TradeSignalOrderEnded;
use TradeManeuver\Trading\Domain\TradeSignal\Exception\InvalidTradeSignalStateException;
use TradeManeuver\Trading\Domain\TradeSignal\ValueObject\SignalOutcomeId;

/**
 * The signal outcome that a trade signal gets when its order reaches a terminal status.
 */
final class TradeSignalEndAfterOrderTest extends TestCase
{
    private const string ENDED_AT = '2026-11-09T11:00:00Z';

    public function test_an_order_refused_by_the_operator_declines_its_trade_signal_with_the_reason_refused_by_operator(): void
    {
        $tradeSignal = TradeSignalBuilder::received();
        $recorder = new TestDomainEventRecorder;

        $tradeSignal->endAfterOrder(OrderStatus::RefusedByOperator, ExecutedQuantity::none(), new SignalOutcomeId(TradeSignalBuilder::OUTCOME_ID), new DateTimeImmutable(self::ENDED_AT), $recorder);

        $outcome = $tradeSignal->outcome();
        $this->assertNotNull($outcome);
        $this->assertSame(SignalOutcomeType::SignalDeclined, $outcome->type);
        $this->assertSame(DeclineReason::RefusedByOperator, $outcome->reason);
        $this->assertSame(TradeSignalBuilder::OUTCOME_ID, $outcome->id->toString());
        $this->assertEquals(new DateTimeImmutable(self::ENDED_AT), $outcome->occurredAt);
        $events = $recorder->events();
        $this->assertCount(1, $events);
        $this->assertInstanceOf(TradeSignalDeclined::class, $events[0]);
        $this->assertSame(TradeSignalBuilder::ID, $events[0]->id->toString());
        $this->assertSame('demo-analytics', $events[0]->source->toString());
        $this->assertSame($outcome, $events[0]->outcome);
        $this->assertSame(DeclineReason::RefusedByOperator, $events[0]->reason);
    }

    public function test_a_filled_order_ends_its_trade_signal_with_an_order_fill_and_the_executed_quantity(): void
    {
        $tradeSignal = TradeSignalBuilder::received();
        $recorder = new TestDomainEventRecorder;

        $tradeSignal->endAfterOrder(OrderStatus::Filled, ExecutedQuantity::of(19), new SignalOutcomeId(TradeSignalBuilder::OUTCOME_ID), new DateTimeImmutable(self::ENDED_AT), $recorder);

        $outcome = $tradeSignal->outcome();
        $this->assertNotNull($outcome);
        $this->assertSame(SignalOutcomeType::OrderFilled, $outcome->type);
        $this->assertSame(19, $outcome->executedQuantity?->units());
        $this->assertNull($outcome->reason);
        $this->assertNull($outcome->violations);
        $this->assertSame(TradeSignalBuilder::OUTCOME_ID, $outcome->id->toString());
        $this->assertEquals(new DateTimeImmutable(self::ENDED_AT), $outcome->occurredAt);
        $events = $recorder->events();
        $this->assertCount(1, $events);
        $this->assertInstanceOf(TradeSignalOrderEnded::class, $events[0]);
        $this->assertSame(TradeSignalBuilder::ID, $events[0]->id->toString());
        $this->assertSame('demo-analytics', $events[0]->source->toString());
        $this->assertSame($outcome, $events[0]->outcome);
        $this->assertSame(19, $events[0]->executedQuantity->units());
    }

    public function test_an_order_rejected_by_the_broker_ends_its_trade_signal_with_an_order_rejection(): void
    {
        $tradeSignal = TradeSignalBuilder::received();
        $recorder = new TestDomainEventRecorder;

        $tradeSignal->endAfterOrder(OrderStatus::Rejected, ExecutedQuantity::none(), new SignalOutcomeId(TradeSignalBuilder::OUTCOME_ID), new DateTimeImmutable(self::ENDED_AT), $recorder);

        $outcome = $tradeSignal->outcome();
        $this->assertNotNull($outcome);
        $this->assertSame(SignalOutcomeType::OrderRejected, $outcome->type);
        $this->assertNull($outcome->executedQuantity, 'An order rejection reports no executed quantity.');
        $this->assertNull($outcome->reason);
        $this->assertNull($outcome->violations);
        $this->assertSame(TradeSignalBuilder::OUTCOME_ID, $outcome->id->toString());
        $this->assertEquals(new DateTimeImmutable(self::ENDED_AT), $outcome->occurredAt);
        $events = $recorder->events();
        $this->assertCount(1, $events);
        $this->assertInstanceOf(TradeSignalOrderEnded::class, $events[0]);
        $this->assertSame(TradeSignalBuilder::ID, $events[0]->id->toString());
        $this->assertSame($outcome, $events[0]->outcome);
        $this->assertSame(0, $events[0]->executedQuantity->units());
    }

    public function test_a_lapsed_order_declines_its_trade_signal_with_the_reason_signal_expired(): void
    {
        $tradeSignal = TradeSignalBuilder::received();
        $recorder = new TestDomainEventRecorder;

        $tradeSignal->endAfterOrder(OrderStatus::Lapsed, ExecutedQuantity::none(), new SignalOutcomeId(TradeSignalBuilder::OUTCOME_ID), new DateTimeImmutable(self::ENDED_AT), $recorder);

        $outcome = $tradeSignal->outcome();
        $this->assertNotNull($outcome);
        $this->assertSame(SignalOutcomeType::SignalDeclined, $outcome->type);
        $this->assertSame(DeclineReason::SignalExpired, $outcome->reason);
        $this->assertNull($outcome->executedQuantity);
        $this->assertEquals(new DateTimeImmutable(self::ENDED_AT), $outcome->occurredAt);
        $events = $recorder->events();
        $this->assertCount(1, $events);
        $this->assertInstanceOf(TradeSignalDeclined::class, $events[0]);
        $this->assertSame($outcome, $events[0]->outcome);
        $this->assertSame(DeclineReason::SignalExpired, $events[0]->reason);
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function executedQuantitiesOfExpiredOrders(): iterable
    {
        yield 'with no fill' => [0];
        yield 'with a partial fill' => [16];
    }

    #[DataProvider('executedQuantitiesOfExpiredOrders')]
    public function test_an_expired_order_ends_its_trade_signal_with_an_order_expiry_and_the_executed_quantity(int $executedQuantity): void
    {
        $tradeSignal = TradeSignalBuilder::received();
        $recorder = new TestDomainEventRecorder;

        $tradeSignal->endAfterOrder(OrderStatus::Expired, ExecutedQuantity::of($executedQuantity), new SignalOutcomeId(TradeSignalBuilder::OUTCOME_ID), new DateTimeImmutable(self::ENDED_AT), $recorder);

        $outcome = $tradeSignal->outcome();
        $this->assertNotNull($outcome);
        $this->assertSame(SignalOutcomeType::OrderExpired, $outcome->type);
        $this->assertSame($executedQuantity, $outcome->executedQuantity?->units());
        $this->assertNull($outcome->reason);
        $this->assertNull($outcome->violations);
        $this->assertSame(TradeSignalBuilder::OUTCOME_ID, $outcome->id->toString());
        $this->assertEquals(new DateTimeImmutable(self::ENDED_AT), $outcome->occurredAt);
        $events = $recorder->events();
        $this->assertCount(1, $events);
        $this->assertInstanceOf(TradeSignalOrderEnded::class, $events[0]);
        $this->assertSame($outcome, $events[0]->outcome);
        $this->assertSame($executedQuantity, $events[0]->executedQuantity->units());
    }

    #[DataProvider('executedQuantitiesOfExpiredOrders')]
    public function test_an_order_the_broker_cancelled_ends_its_trade_signal_with_an_order_cancellation_and_the_executed_quantity(int $executedQuantity): void
    {
        $tradeSignal = TradeSignalBuilder::received();
        $recorder = new TestDomainEventRecorder;

        $tradeSignal->endAfterOrder(OrderStatus::Cancelled, ExecutedQuantity::of($executedQuantity), new SignalOutcomeId(TradeSignalBuilder::OUTCOME_ID), new DateTimeImmutable(self::ENDED_AT), $recorder);

        $outcome = $tradeSignal->outcome();
        $this->assertNotNull($outcome);
        $this->assertSame(SignalOutcomeType::OrderCancelled, $outcome->type);
        $this->assertSame($executedQuantity, $outcome->executedQuantity?->units());
        $this->assertNull($outcome->reason);
        $this->assertNull($outcome->violations);
        $this->assertSame(TradeSignalBuilder::OUTCOME_ID, $outcome->id->toString());
        $this->assertEquals(new DateTimeImmutable(self::ENDED_AT), $outcome->occurredAt);
        $events = $recorder->events();
        $this->assertCount(1, $events);
        $this->assertInstanceOf(TradeSignalOrderEnded::class, $events[0]);
        $this->assertSame($outcome, $events[0]->outcome);
        $this->assertSame($executedQuantity, $events[0]->executedQuantity->units());
    }

    /**
     * @return iterable<string, array{OrderStatus}>
     */
    public static function statusesWithoutSignalOutcome(): iterable
    {
        yield 'awaiting approval' => [OrderStatus::AwaitingApproval];
        yield 'approved' => [OrderStatus::Approved];
        yield 'submitting' => [OrderStatus::Submitting];
        yield 'open' => [OrderStatus::Open];
        yield 'cancelling' => [OrderStatus::Cancelling];
    }

    #[DataProvider('statusesWithoutSignalOutcome')]
    public function test_an_order_status_without_a_signal_outcome_is_refused(OrderStatus $status): void
    {
        $tradeSignal = TradeSignalBuilder::received();
        $recorder = new TestDomainEventRecorder;

        $this->expectException(InvalidTradeSignalStateException::class);

        try {
            $tradeSignal->endAfterOrder($status, ExecutedQuantity::none(), new SignalOutcomeId(TradeSignalBuilder::OUTCOME_ID), new DateTimeImmutable(self::ENDED_AT), $recorder);
        } finally {
            $this->assertNull($tradeSignal->outcome());
            $this->assertSame([], $recorder->events());
        }
    }

    public function test_a_trade_signal_that_has_a_signal_outcome_is_not_ended_again(): void
    {
        $tradeSignal = TradeSignalBuilder::rejected();
        $outcome = $tradeSignal->outcome();
        $recorder = new TestDomainEventRecorder;

        $this->expectException(InvalidTradeSignalStateException::class);

        try {
            $tradeSignal->endAfterOrder(OrderStatus::RefusedByOperator, ExecutedQuantity::none(), new SignalOutcomeId('019a5a6e-0000-7000-8000-0000000000b2'), new DateTimeImmutable(self::ENDED_AT), $recorder);
        } finally {
            $this->assertSame($outcome, $tradeSignal->outcome());
            $this->assertSame([], $recorder->events());
        }
    }
}
