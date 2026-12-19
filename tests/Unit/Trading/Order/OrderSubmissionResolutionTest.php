<?php

declare(strict_types=1);

namespace Tests\Unit\Trading\Order;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Trading\Order\Support\OrderBuilder;
use Tests\Unit\Trading\Support\TestDomainEventRecorder;
use Tests\Unit\Trading\TradeSignal\Support\TradeSignalBuilder;
use TradeManeuver\Trading\Domain\Order\Enum\ExecutionProgress;
use TradeManeuver\Trading\Domain\Order\Enum\OrderStatus;
use TradeManeuver\Trading\Domain\Order\Event\OrderAccepted;
use TradeManeuver\Trading\Domain\Order\Event\OrderCancelled;
use TradeManeuver\Trading\Domain\Order\Event\OrderFilled;
use TradeManeuver\Trading\Domain\Order\Event\OrderLapsed;
use TradeManeuver\Trading\Domain\Order\Event\OrderPartlyFilled;
use TradeManeuver\Trading\Domain\Order\Event\OrderRejected;
use TradeManeuver\Trading\Domain\Order\Exception\InvalidOrderValueException;
use TradeManeuver\Trading\Domain\Order\ValueObject\BrokerOrderId;
use TradeManeuver\Trading\Domain\Order\ValueObject\ExecutedQuantity;
use TradeManeuver\Trading\Domain\Order\ValueObject\OrderRejection;
use TradeManeuver\Trading\Domain\Order\ValueObject\OrderStatusAtBroker;

/**
 * The broker's answer to a status query for a submitting order, whose submission outcome is uncertain. The order of
 * the builder has the quantity 95, and its signal validity ends at 2026-11-10T16:00:00Z.
 */
final class OrderSubmissionResolutionTest extends TestCase
{
    private const string RESOLVED_AT = '2026-11-09T11:05:00.250000Z';

    private const string AFTER_SIGNAL_VALIDITY = '2026-11-10T16:05:00.250000Z';

    private const string BROKER_ORDER_ID = 'DEMO-BROKER-ORDER-7';

    public function test_an_order_found_open_and_partly_filled_becomes_open_with_the_broker_order_identity_and_its_execution_progress(): void
    {
        $order = OrderBuilder::submitting();
        $recorder = new TestDomainEventRecorder;

        $changed = $order->resolveSubmission(OrderStatusAtBroker::open(new BrokerOrderId(self::BROKER_ORDER_ID), ExecutedQuantity::of(5)), self::validUntil(), new DateTimeImmutable(self::RESOLVED_AT), $recorder);

        $this->assertTrue($changed);
        $state = $order->state();
        $this->assertSame(OrderStatus::Open, $state->status);
        $this->assertSame(self::BROKER_ORDER_ID, $state->brokerOrderId?->toString());
        $this->assertSame(ExecutionProgress::Partial, $state->executionProgress);
        $this->assertSame(5, $state->executedQuantity->units());
        $this->assertSame(95, $state->quantity->units());
        $this->assertNull($state->endedAt, 'An open order has not ended.');
        $this->assertSame(OrderBuilder::SUBMITTED_AT, $state->submissionStartedAt?->format('Y-m-d\TH:i:s\Z'));
        $events = $recorder->events();
        $this->assertCount(2, $events);
        [$accepted, $partlyFilled] = $events;
        $this->assertInstanceOf(OrderAccepted::class, $accepted);
        $this->assertSame(OrderBuilder::ID, $accepted->id->toString());
        $this->assertSame(TradeSignalBuilder::ID, $accepted->tradeSignalId->toString());
        $this->assertSame('tm-'.OrderBuilder::ID, $accepted->clientOrderId->toString());
        $this->assertSame(self::BROKER_ORDER_ID, $accepted->brokerOrderId->toString());
        $this->assertSame(self::RESOLVED_AT, $accepted->acceptedAt->format('Y-m-d\TH:i:s.u\Z'));
        $this->assertInstanceOf(OrderPartlyFilled::class, $partlyFilled);
        $this->assertSame(OrderBuilder::ID, $partlyFilled->id->toString());
        $this->assertSame('tm-'.OrderBuilder::ID, $partlyFilled->clientOrderId->toString());
        $this->assertSame(self::BROKER_ORDER_ID, $partlyFilled->brokerOrderId->toString());
        $this->assertSame(5, $partlyFilled->executedQuantity->units());
        $this->assertSame(self::RESOLVED_AT, $partlyFilled->filledAt->format('Y-m-d\TH:i:s.u\Z'));
    }

    public function test_an_order_found_open_with_no_fill_becomes_open_with_no_execution_progress_and_records_only_its_acceptance(): void
    {
        $order = OrderBuilder::submitting();
        $recorder = new TestDomainEventRecorder;

        $changed = $order->resolveSubmission(OrderStatusAtBroker::open(new BrokerOrderId(self::BROKER_ORDER_ID), ExecutedQuantity::none()), self::validUntil(), new DateTimeImmutable(self::RESOLVED_AT), $recorder);

        $this->assertTrue($changed);
        $this->assertSame(OrderStatus::Open, $order->state()->status);
        $this->assertSame(ExecutionProgress::None, $order->state()->executionProgress);
        $this->assertSame(0, $order->state()->executedQuantity->units());
        $events = $recorder->events();
        $this->assertCount(1, $events);
        $this->assertInstanceOf(OrderAccepted::class, $events[0]);
    }

    public function test_an_order_found_open_after_its_signal_validity_ended_becomes_open_and_does_not_lapse(): void
    {
        $order = OrderBuilder::submitting();

        $order->resolveSubmission(OrderStatusAtBroker::open(new BrokerOrderId(self::BROKER_ORDER_ID), ExecutedQuantity::none()), self::validUntil(), new DateTimeImmutable(self::AFTER_SIGNAL_VALIDITY), new TestDomainEventRecorder);

        $this->assertSame(OrderStatus::Open, $order->state()->status, 'An order the broker holds goes through cancelling at the end of signal validity instead.');
        $this->assertFalse($order->hasEnded());
    }

    public function test_an_order_found_rejected_ends_as_rejected_with_the_reason_the_broker_gives(): void
    {
        $order = OrderBuilder::submitting();
        $recorder = new TestDomainEventRecorder;

        $changed = $order->resolveSubmission(OrderStatusAtBroker::rejected(new OrderRejection('The broker rejects every order for the instrument.')), self::validUntil(), new DateTimeImmutable(self::RESOLVED_AT), $recorder);

        $this->assertTrue($changed);
        $this->assertTrue($order->hasEnded());
        $state = $order->state();
        $this->assertSame(OrderStatus::Rejected, $state->status);
        $this->assertNull($state->brokerOrderId);
        $this->assertSame(ExecutionProgress::None, $state->executionProgress);
        $this->assertSame(self::RESOLVED_AT, $state->endedAt?->format('Y-m-d\TH:i:s.u\Z'));
        $events = $recorder->events();
        $this->assertCount(1, $events);
        $rejected = $events[0];
        $this->assertInstanceOf(OrderRejected::class, $rejected);
        $this->assertSame(OrderBuilder::ID, $rejected->id->toString());
        $this->assertSame(TradeSignalBuilder::ID, $rejected->tradeSignalId->toString());
        $this->assertSame('tm-'.OrderBuilder::ID, $rejected->clientOrderId->toString());
        $this->assertSame('The broker rejects every order for the instrument.', $rejected->rejection->reason());
        $this->assertSame(self::RESOLVED_AT, $rejected->rejectedAt->format('Y-m-d\TH:i:s.u\Z'));
    }

    public function test_an_order_found_completely_filled_ends_as_filled_with_the_entire_quantity_executed(): void
    {
        $order = OrderBuilder::submitting();
        $recorder = new TestDomainEventRecorder;

        $changed = $order->resolveSubmission(OrderStatusAtBroker::filled(new BrokerOrderId(self::BROKER_ORDER_ID), ExecutedQuantity::of(95)), self::validUntil(), new DateTimeImmutable(self::RESOLVED_AT), $recorder);

        $this->assertTrue($changed);
        $this->assertTrue($order->hasEnded());
        $state = $order->state();
        $this->assertSame(OrderStatus::Filled, $state->status);
        $this->assertSame(self::BROKER_ORDER_ID, $state->brokerOrderId?->toString());
        $this->assertSame(ExecutionProgress::Complete, $state->executionProgress);
        $this->assertSame(95, $state->executedQuantity->units());
        $this->assertNull($state->cancellationReason);
        $this->assertSame(self::RESOLVED_AT, $state->endedAt?->format('Y-m-d\TH:i:s.u\Z'));
        $events = $recorder->events();
        $this->assertCount(2, $events);
        [$accepted, $filled] = $events;
        $this->assertInstanceOf(OrderAccepted::class, $accepted);
        $this->assertSame(self::BROKER_ORDER_ID, $accepted->brokerOrderId->toString());
        $this->assertInstanceOf(OrderFilled::class, $filled);
        $this->assertSame(OrderBuilder::ID, $filled->id->toString());
        $this->assertSame(TradeSignalBuilder::ID, $filled->tradeSignalId->toString());
        $this->assertSame('tm-'.OrderBuilder::ID, $filled->clientOrderId->toString());
        $this->assertSame(self::BROKER_ORDER_ID, $filled->brokerOrderId->toString());
        $this->assertSame(95, $filled->executedQuantity->units());
        $this->assertSame(self::RESOLVED_AT, $filled->filledAt->format('Y-m-d\TH:i:s.u\Z'));
    }

    /**
     * @return iterable<string, array{OrderStatusAtBroker, string}>
     */
    public static function answersThatContradictTheOrderQuantity(): iterable
    {
        $brokerOrderId = new BrokerOrderId(self::BROKER_ORDER_ID);
        $order = 'the order "'.OrderBuilder::ID.'"';
        yield 'filled with part of the quantity executed' => [OrderStatusAtBroker::filled($brokerOrderId, ExecutedQuantity::of(94)), 'The broker reports the order "'.OrderBuilder::ID.'" filled with the executed quantity 94, which is not its quantity 95.'];
        yield 'open with more than the quantity executed' => [OrderStatusAtBroker::open($brokerOrderId, ExecutedQuantity::of(96)), 'The executed quantity 96 exceeds the quantity 95 of '.$order.'.'];
        yield 'open with the entire quantity executed' => [OrderStatusAtBroker::open($brokerOrderId, ExecutedQuantity::of(95)), 'The broker reports the order "'.OrderBuilder::ID.'" open with the executed quantity 95, which leaves nothing of its quantity 95 open.'];
    }

    #[DataProvider('answersThatContradictTheOrderQuantity')]
    public function test_an_answer_that_contradicts_the_order_quantity_is_refused_and_changes_nothing(OrderStatusAtBroker $answer, string $message): void
    {
        $order = OrderBuilder::submitting();
        $before = $order->state();
        $recorder = new TestDomainEventRecorder;

        try {
            $order->resolveSubmission($answer, self::validUntil(), new DateTimeImmutable(self::RESOLVED_AT), $recorder);
            $this->fail('The answer was expected to be refused.');
        } catch (InvalidOrderValueException $refusal) {
            $this->assertSame($message, $refusal->getMessage());
        }

        $this->assertEquals($before, $order->state());
        $this->assertSame([], $recorder->events());
    }

    public function test_an_order_found_cancelled_by_the_broker_ends_as_cancelled_with_the_executed_quantity(): void
    {
        $order = OrderBuilder::submitting();
        $recorder = new TestDomainEventRecorder;

        $changed = $order->resolveSubmission(OrderStatusAtBroker::cancelled(new BrokerOrderId(self::BROKER_ORDER_ID), ExecutedQuantity::of(5)), self::validUntil(), new DateTimeImmutable(self::RESOLVED_AT), $recorder);

        $this->assertTrue($changed);
        $this->assertTrue($order->hasEnded());
        $this->assertSame(5, $order->executedQuantity()->units());
        $state = $order->state();
        $this->assertSame(OrderStatus::Cancelled, $state->status);
        $this->assertSame(self::BROKER_ORDER_ID, $state->brokerOrderId?->toString());
        $this->assertSame(ExecutionProgress::Partial, $state->executionProgress);
        $this->assertSame(5, $state->executedQuantity->units());
        $this->assertNull($state->cancellationReason, 'Trade Maneuver did not ask the broker to cancel the order.');
        $this->assertSame(self::RESOLVED_AT, $state->endedAt?->format('Y-m-d\TH:i:s.u\Z'));
        $this->assertNull($order->cancellationToRequest(), 'An order the broker cancelled is never cancelled again.');
        $events = $recorder->events();
        $this->assertCount(2, $events);
        [$accepted, $cancelled] = $events;
        $this->assertInstanceOf(OrderAccepted::class, $accepted);
        $this->assertSame(self::BROKER_ORDER_ID, $accepted->brokerOrderId->toString());
        $this->assertInstanceOf(OrderCancelled::class, $cancelled);
        $this->assertSame(OrderBuilder::ID, $cancelled->id->toString());
        $this->assertSame(TradeSignalBuilder::ID, $cancelled->tradeSignalId->toString());
        $this->assertSame('tm-'.OrderBuilder::ID, $cancelled->clientOrderId?->toString());
        $this->assertSame(self::BROKER_ORDER_ID, $cancelled->brokerOrderId?->toString());
        $this->assertSame(5, $cancelled->executedQuantity->units());
        $this->assertSame(self::RESOLVED_AT, $cancelled->cancelledAt->format('Y-m-d\TH:i:s.u\Z'));
    }

    public function test_an_order_found_cancelled_by_the_broker_with_no_fill_ends_as_cancelled_with_the_executed_quantity_zero(): void
    {
        $order = OrderBuilder::submitting();
        $recorder = new TestDomainEventRecorder;

        $order->resolveSubmission(OrderStatusAtBroker::cancelled(new BrokerOrderId(self::BROKER_ORDER_ID), ExecutedQuantity::none()), self::validUntil(), new DateTimeImmutable(self::RESOLVED_AT), $recorder);

        $this->assertSame(OrderStatus::Cancelled, $order->state()->status);
        $this->assertSame(ExecutionProgress::None, $order->state()->executionProgress);
        $cancelled = $recorder->events()[1] ?? null;
        $this->assertInstanceOf(OrderCancelled::class, $cancelled);
        $this->assertSame(0, $cancelled->executedQuantity->units());
    }

    public function test_an_order_found_cancelled_by_the_broker_with_the_entire_quantity_executed_is_refused(): void
    {
        $order = OrderBuilder::submitting();
        $before = $order->state();

        try {
            $order->resolveSubmission(OrderStatusAtBroker::cancelled(new BrokerOrderId(self::BROKER_ORDER_ID), ExecutedQuantity::of(95)), self::validUntil(), new DateTimeImmutable(self::RESOLVED_AT), new TestDomainEventRecorder);
            $this->fail('A cancellation after the entire quantity was executed was expected to be refused.');
        } catch (InvalidOrderValueException $refusal) {
            $this->assertSame('The broker reports the order "'.OrderBuilder::ID.'" cancelled with the executed quantity 95, which leaves nothing of its quantity 95 to cancel.', $refusal->getMessage());
        }

        $this->assertEquals($before, $order->state());
    }

    public function test_an_order_the_broker_does_not_know_stays_submitting_while_its_signal_validity_lasts(): void
    {
        $order = OrderBuilder::submitting();
        $before = $order->state();
        $recorder = new TestDomainEventRecorder;

        $changed = $order->resolveSubmission(OrderStatusAtBroker::unknown(), self::validUntil(), new DateTimeImmutable('2026-11-10T15:59:59.999999Z'), $recorder);

        $this->assertFalse($changed);
        $this->assertEquals($before, $order->state());
        $this->assertSame(OrderStatus::Submitting, $order->state()->status);
        $this->assertSame([], $recorder->events());
    }

    public function test_an_order_the_broker_does_not_know_lapses_once_its_signal_validity_has_ended(): void
    {
        $order = OrderBuilder::submitting();
        $recorder = new TestDomainEventRecorder;

        $changed = $order->resolveSubmission(OrderStatusAtBroker::unknown(), self::validUntil(), new DateTimeImmutable(self::AFTER_SIGNAL_VALIDITY), $recorder);

        $this->assertTrue($changed);
        $this->assertTrue($order->hasEnded());
        $state = $order->state();
        $this->assertSame(OrderStatus::Lapsed, $state->status);
        $this->assertNull($state->brokerOrderId);
        $this->assertSame(ExecutionProgress::None, $state->executionProgress);
        $this->assertSame(OrderBuilder::SUBMITTED_AT, $state->submissionStartedAt?->format('Y-m-d\TH:i:s\Z'), 'A lapsed order keeps the time its submission started.');
        $this->assertSame(self::AFTER_SIGNAL_VALIDITY, $state->endedAt?->format('Y-m-d\TH:i:s.u\Z'));
        $events = $recorder->events();
        $this->assertCount(1, $events);
        $lapsed = $events[0];
        $this->assertInstanceOf(OrderLapsed::class, $lapsed);
        $this->assertSame(OrderBuilder::ID, $lapsed->id->toString());
        $this->assertSame(TradeSignalBuilder::ID, $lapsed->tradeSignalId->toString());
        $this->assertSame(OrderStatus::Submitting, $lapsed->previousStatus);
        $this->assertSame('tm-'.OrderBuilder::ID, $lapsed->clientOrderId?->toString());
        $this->assertSame(self::AFTER_SIGNAL_VALIDITY, $lapsed->lapsedAt->format('Y-m-d\TH:i:s.u\Z'));
    }

    public function test_an_order_the_broker_does_not_know_lapses_at_the_moment_its_signal_validity_ends(): void
    {
        $order = OrderBuilder::submitting();

        $changed = $order->resolveSubmission(OrderStatusAtBroker::unknown(), self::validUntil(), self::validUntil(), new TestDomainEventRecorder);

        $this->assertTrue($changed);
        $this->assertSame(OrderStatus::Lapsed, $order->state()->status);
    }

    public function test_an_answer_for_an_order_no_longer_submitting_changes_nothing(): void
    {
        $order = OrderBuilder::open();
        $before = $order->state();
        $recorder = new TestDomainEventRecorder;

        $changed = $order->resolveSubmission(OrderStatusAtBroker::open(new BrokerOrderId(self::BROKER_ORDER_ID), ExecutedQuantity::of(5)), self::validUntil(), new DateTimeImmutable(self::RESOLVED_AT), $recorder);

        $this->assertFalse($changed);
        $this->assertEquals($before, $order->state());
        $this->assertSame([], $recorder->events());
    }

    private static function validUntil(): DateTimeImmutable
    {
        return new DateTimeImmutable(TradeSignalBuilder::VALID_UNTIL);
    }
}
