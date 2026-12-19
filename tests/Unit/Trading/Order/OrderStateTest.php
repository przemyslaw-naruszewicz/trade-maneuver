<?php

declare(strict_types=1);

namespace Tests\Unit\Trading\Order;

use DateTimeImmutable;
use Error;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;
use Tests\Unit\Trading\Order\Support\OrderBuilder;
use Tests\Unit\Trading\Support\TestDomainEventRecorder;
use Tests\Unit\Trading\TradeSignal\Support\TradeSignalBuilder;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\ValueObject\OrderAmount;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\ValueObject\OrderSettings;
use TradeManeuver\Trading\Domain\Order\Dto\OrderStateDto;
use TradeManeuver\Trading\Domain\Order\Enum\CancellationReason;
use TradeManeuver\Trading\Domain\Order\Enum\ExecutionProgress;
use TradeManeuver\Trading\Domain\Order\Enum\OrderStatus;
use TradeManeuver\Trading\Domain\Order\Event\OrderAccepted;
use TradeManeuver\Trading\Domain\Order\Event\OrderApproved;
use TradeManeuver\Trading\Domain\Order\Event\OrderCancelled;
use TradeManeuver\Trading\Domain\Order\Event\OrderCreated;
use TradeManeuver\Trading\Domain\Order\Event\OrderExpired;
use TradeManeuver\Trading\Domain\Order\Event\OrderFilled;
use TradeManeuver\Trading\Domain\Order\Event\OrderLapsed;
use TradeManeuver\Trading\Domain\Order\Event\OrderRefused;
use TradeManeuver\Trading\Domain\Order\Event\OrderSubmissionStarted;
use TradeManeuver\Trading\Domain\Order\Exception\InvalidOrderStateException;
use TradeManeuver\Trading\Domain\Order\Order;
use TradeManeuver\Trading\Domain\Order\ValueObject\BrokerOrderId;
use TradeManeuver\Trading\Domain\Order\ValueObject\ClientOrderId;
use TradeManeuver\Trading\Domain\Order\ValueObject\ExecutedQuantity;
use TradeManeuver\Trading\Domain\Order\ValueObject\LimitPrice;
use TradeManeuver\Trading\Domain\Order\ValueObject\OrderId;
use TradeManeuver\Trading\Domain\Order\ValueObject\OrderQuantity;
use TradeManeuver\Trading\Domain\Order\ValueObject\OrderStatusAtBroker;
use TradeManeuver\Trading\Domain\Order\ValueObject\OrderSubmission;

final class OrderStateTest extends TestCase
{
    /** Stands for the submission start time that the status of a stored state implies. */
    private const string SUBMISSION_START_OF_THE_STATUS = 'of the status';

    public function test_the_state_is_a_detached_copy(): void
    {
        $order = OrderBuilder::awaitingApproval();

        $this->assertNotSame($order->state(), $order->state());
    }

    public function test_the_settings_snapshot_cannot_be_changed(): void
    {
        $order = OrderBuilder::awaitingApproval();
        $settings = $order->state()->settings;

        try {
            (new ReflectionProperty($settings, 'orderAmount'))->setValue($settings, OrderAmount::of('5000.00', 'EUR'));
            $this->fail('The settings snapshot must not accept a new order amount.');
        } catch (Error $error) {
            $this->assertStringContainsString('Cannot modify readonly property', $error->getMessage());
        }

        $this->assertSame('1000.00', $order->state()->settings->orderAmount->amount());
    }

    public function test_the_state_cannot_be_given_another_snapshot(): void
    {
        $order = OrderBuilder::awaitingApproval();
        $state = $order->state();

        try {
            (new ReflectionProperty($state, 'settings'))->setValue($state, OrderBuilder::settings('5000.00', '5.00'));
            $this->fail('The state DTO must not accept another settings snapshot.');
        } catch (Error $error) {
            $this->assertStringContainsString('Cannot modify readonly property', $error->getMessage());
        }

        $this->assertEquals(OrderBuilder::settings(), $order->state()->settings);
    }

    /**
     * @return iterable<string, array{class-string}>
     */
    public static function immutableTypes(): iterable
    {
        yield 'state DTO' => [OrderStateDto::class];
        yield 'settings snapshot' => [OrderSettings::class];
        yield 'created event' => [OrderCreated::class];
        yield 'approved event' => [OrderApproved::class];
        yield 'refused event' => [OrderRefused::class];
        yield 'submission started event' => [OrderSubmissionStarted::class];
        yield 'accepted event' => [OrderAccepted::class];
        yield 'filled event' => [OrderFilled::class];
        yield 'cancelled event' => [OrderCancelled::class];
        yield 'lapsed event' => [OrderLapsed::class];
        yield 'answer of the broker to a status query' => [OrderStatusAtBroker::class];
        yield 'submission' => [OrderSubmission::class];
        yield 'client order identity' => [ClientOrderId::class];
        yield 'broker order identity' => [BrokerOrderId::class];
        yield 'executed quantity' => [ExecutedQuantity::class];
        yield 'identity' => [OrderId::class];
        yield 'limit price' => [LimitPrice::class];
        yield 'quantity' => [OrderQuantity::class];
    }

    /**
     * The values these types hold are themselves immutable: Money, DateTimeImmutable, enums, scalars, and the
     * readonly value objects of the investment configuration and the trade signal.
     *
     * @param  class-string  $type
     */
    #[DataProvider('immutableTypes')]
    public function test_the_state_dto_and_its_values_are_readonly(string $type): void
    {
        $this->assertTrue((new ReflectionClass($type))->isReadOnly(), $type.' must be a readonly class.');
    }

    public function test_rebuilding_keeps_the_stored_state(): void
    {
        $created = OrderBuilder::awaitingApproval();

        $rebuilt = Order::fromStoredState($created->id(), $created->state());

        $this->assertSame(OrderBuilder::ID, $rebuilt->id()->toString());
        $this->assertEquals($created->state(), $rebuilt->state());
    }

    public function test_a_state_taken_before_an_approval_keeps_the_values_it_had(): void
    {
        $order = OrderBuilder::awaitingApproval();
        $before = $order->state();

        $order->approve(LimitPrice::of('10.50', 'EUR'), new DateTimeImmutable(TradeSignalBuilder::VALID_UNTIL), new DateTimeImmutable('2026-11-09T11:00:00Z'), new TestDomainEventRecorder);

        $this->assertSame(OrderStatus::AwaitingApproval, $before->status);
        $this->assertSame('10.20', $before->limitPrice->amount());
        $this->assertSame(98, $before->quantity->units());
        $this->assertSame('10.50', $order->state()->limitPrice->amount());
    }

    public function test_rebuilding_keeps_the_status_and_the_end_time_of_a_refused_order(): void
    {
        $refused = OrderBuilder::awaitingApproval();
        $refused->refuse(new DateTimeImmutable('2026-11-09T11:00:00.250000Z'), new TestDomainEventRecorder);

        $rebuilt = Order::fromStoredState($refused->id(), $refused->state());

        $this->assertSame(OrderStatus::RefusedByOperator, $rebuilt->state()->status);
        $this->assertSame('2026-11-09T11:00:00.250000Z', $rebuilt->state()->endedAt?->format('Y-m-d\TH:i:s.u\Z'));
        $this->assertEquals($refused->state(), $rebuilt->state());
    }

    /**
     * @return iterable<string, array{OrderStatus, ?string}>
     */
    public static function storedStatesTheOrderProduces(): iterable
    {
        yield 'awaiting approval without an end time' => [OrderStatus::AwaitingApproval, null];
        yield 'approved without an end time' => [OrderStatus::Approved, null];
        yield 'refused by the operator with an end time' => [OrderStatus::RefusedByOperator, '2026-11-09T11:00:00Z'];
    }

    #[DataProvider('storedStatesTheOrderProduces')]
    public function test_a_stored_state_the_order_produces_rebuilds(OrderStatus $status, ?string $endedAt): void
    {
        $state = self::storedState($status, $endedAt);

        $rebuilt = Order::fromStoredState(new OrderId(OrderBuilder::ID), $state);

        $this->assertEquals($state, $rebuilt->state());
    }

    public function test_an_order_rebuilt_from_stored_state_records_only_the_events_of_its_later_operations(): void
    {
        $rebuilt = Order::fromStoredState(new OrderId(OrderBuilder::ID), self::storedState(OrderStatus::AwaitingApproval, null));
        $recorder = new TestDomainEventRecorder;

        $rebuilt->refuse(new DateTimeImmutable('2026-11-09T11:00:00Z'), $recorder);

        $events = $recorder->events();
        $this->assertCount(1, $events);
        $this->assertInstanceOf(OrderRefused::class, $events[0]);
    }

    /**
     * @return iterable<string, array{OrderStatus, ?string, string}>
     */
    public static function storedStatesTheOrderNeverProduces(): iterable
    {
        yield 'refused by the operator without an end time' => [
            OrderStatus::RefusedByOperator,
            null,
            'The stored order "'.OrderBuilder::ID.'" is refused_by_operator, so it must have an end time.',
        ];
        yield 'awaiting approval with an end time' => [
            OrderStatus::AwaitingApproval,
            '2026-11-09T11:00:00Z',
            'The stored order "'.OrderBuilder::ID.'" is awaiting_approval, so it must not have an end time.',
        ];
        yield 'approved with an end time' => [
            OrderStatus::Approved,
            '2026-11-09T11:00:00Z',
            'The stored order "'.OrderBuilder::ID.'" is approved, so it must not have an end time.',
        ];
    }

    #[DataProvider('storedStatesTheOrderNeverProduces')]
    public function test_a_stored_state_the_order_never_produces_is_refused(OrderStatus $status, ?string $endedAt, string $message): void
    {
        $this->expectException(InvalidOrderStateException::class);
        $this->expectExceptionMessage($message);

        Order::fromStoredState(new OrderId(OrderBuilder::ID), self::storedState($status, $endedAt));
    }

    public function test_rebuilding_keeps_the_broker_order_identity_and_the_execution_progress_of_a_filled_order(): void
    {
        $filled = OrderBuilder::open();
        $filled->recordFill(ExecutedQuantity::of(95), new DateTimeImmutable('2026-11-09T11:05:00Z'), new TestDomainEventRecorder);

        $rebuilt = Order::fromStoredState($filled->id(), $filled->state());

        $this->assertSame(OrderStatus::Filled, $rebuilt->state()->status);
        $this->assertSame(OrderBuilder::BROKER_ORDER_ID, $rebuilt->state()->brokerOrderId?->toString());
        $this->assertSame(ExecutionProgress::Complete, $rebuilt->state()->executionProgress);
        $this->assertSame(95, $rebuilt->state()->executedQuantity->units());
        $this->assertEquals($filled->state(), $rebuilt->state());
    }

    public function test_rebuilding_keeps_the_execution_progress_and_the_executed_quantity_of_a_partly_filled_order(): void
    {
        $partlyFilled = OrderBuilder::open();
        $partlyFilled->recordFill(ExecutedQuantity::of(40), new DateTimeImmutable('2026-11-09T11:05:00Z'), new TestDomainEventRecorder);

        $rebuilt = Order::fromStoredState($partlyFilled->id(), $partlyFilled->state());

        $this->assertSame(OrderStatus::Open, $rebuilt->state()->status);
        $this->assertSame(ExecutionProgress::Partial, $rebuilt->state()->executionProgress);
        $this->assertSame(40, $rebuilt->state()->executedQuantity->units());
        $this->assertEquals($partlyFilled->state(), $rebuilt->state());
    }

    public function test_rebuilding_keeps_the_status_and_the_end_time_of_a_rejected_order(): void
    {
        $rejected = OrderBuilder::rejected();

        $rebuilt = Order::fromStoredState($rejected->id(), $rejected->state());

        $this->assertSame(OrderStatus::Rejected, $rebuilt->state()->status);
        $this->assertEquals($rejected->state(), $rebuilt->state());
    }

    /**
     * @return iterable<string, array{OrderStatus, ?string, ?string, ExecutionProgress, int}>
     */
    public static function storedExecutionStatesTheOrderProduces(): iterable
    {
        yield 'submitting without a broker order identity' => [OrderStatus::Submitting, null, null, ExecutionProgress::None, 0];
        yield 'open with a broker order identity and no execution' => [OrderStatus::Open, null, 'DEMO-BROKER-ORDER-1', ExecutionProgress::None, 0];
        yield 'filled with an end time, a broker order identity, and the entire quantity executed' => [OrderStatus::Filled, '2026-11-09T11:05:00Z', 'DEMO-BROKER-ORDER-1', ExecutionProgress::Complete, 98];
        yield 'open with partial execution progress and part of the quantity executed' => [OrderStatus::Open, null, 'DEMO-BROKER-ORDER-1', ExecutionProgress::Partial, 97];
        yield 'rejected with an end time, no broker order identity, and no execution' => [OrderStatus::Rejected, '2026-11-09T11:00:02Z', null, ExecutionProgress::None, 0];
    }

    #[DataProvider('storedExecutionStatesTheOrderProduces')]
    public function test_a_stored_execution_state_the_order_produces_rebuilds(OrderStatus $status, ?string $endedAt, ?string $brokerOrderId, ExecutionProgress $executionProgress, int $executedQuantity): void
    {
        $state = self::storedExecutionState($status, $endedAt, $brokerOrderId, $executionProgress, $executedQuantity);

        $rebuilt = Order::fromStoredState(new OrderId(OrderBuilder::ID), $state);

        $this->assertEquals($state, $rebuilt->state());
    }

    public function test_an_open_order_rebuilt_from_stored_state_records_only_the_events_of_its_later_operations(): void
    {
        $rebuilt = Order::fromStoredState(new OrderId(OrderBuilder::ID), self::storedExecutionState(OrderStatus::Open, null, 'DEMO-BROKER-ORDER-1', ExecutionProgress::None, 0));
        $recorder = new TestDomainEventRecorder;

        $rebuilt->recordFill(ExecutedQuantity::of(98), new DateTimeImmutable('2026-11-09T11:05:00Z'), $recorder);

        $events = $recorder->events();
        $this->assertCount(1, $events);
        $this->assertInstanceOf(OrderFilled::class, $events[0]);
    }

    /**
     * @return iterable<string, array{OrderStatus, ?string, ?string, ExecutionProgress, int, string}>
     */
    public static function storedExecutionStatesTheOrderNeverProduces(): iterable
    {
        $order = 'The stored order "'.OrderBuilder::ID.'"';
        yield 'submitting with an end time' => [OrderStatus::Submitting, '2026-11-09T11:05:00Z', null, ExecutionProgress::None, 0, $order.' is submitting, so it must not have an end time.'];
        yield 'open with an end time' => [OrderStatus::Open, '2026-11-09T11:05:00Z', 'DEMO-BROKER-ORDER-1', ExecutionProgress::None, 0, $order.' is open, so it must not have an end time.'];
        yield 'filled without an end time' => [OrderStatus::Filled, null, 'DEMO-BROKER-ORDER-1', ExecutionProgress::Complete, 98, $order.' is filled, so it must have an end time.'];
        yield 'submitting with a broker order identity' => [OrderStatus::Submitting, null, 'DEMO-BROKER-ORDER-1', ExecutionProgress::None, 0, $order.' is submitting, so it must not have a broker order identity.'];
        yield 'approved with a broker order identity' => [OrderStatus::Approved, null, 'DEMO-BROKER-ORDER-1', ExecutionProgress::None, 0, $order.' is approved, so it must not have a broker order identity.'];
        yield 'open without a broker order identity' => [OrderStatus::Open, null, null, ExecutionProgress::None, 0, $order.' is open, so it must have a broker order identity.'];
        yield 'filled without a broker order identity' => [OrderStatus::Filled, '2026-11-09T11:05:00Z', null, ExecutionProgress::Complete, 98, $order.' is filled, so it must have a broker order identity.'];
        yield 'filled without complete execution progress' => [OrderStatus::Filled, '2026-11-09T11:05:00Z', 'DEMO-BROKER-ORDER-1', ExecutionProgress::None, 0, $order.' is filled, so its execution progress must be complete.'];
        yield 'refused by the operator with complete execution progress' => [OrderStatus::RefusedByOperator, '2026-11-09T11:00:00Z', null, ExecutionProgress::Complete, 98, $order.' is refused_by_operator, so its execution progress must be none.'];
        yield 'complete execution progress with part of the quantity executed' => [OrderStatus::Filled, '2026-11-09T11:05:00Z', 'DEMO-BROKER-ORDER-1', ExecutionProgress::Complete, 97, $order.' has the execution progress complete, which does not match the executed quantity 97 of 98.'];
        yield 'rejected without an end time' => [OrderStatus::Rejected, null, null, ExecutionProgress::None, 0, $order.' is rejected, so it must have an end time.'];
        yield 'rejected with a broker order identity' => [OrderStatus::Rejected, '2026-11-09T11:00:02Z', 'DEMO-BROKER-ORDER-1', ExecutionProgress::None, 0, $order.' is rejected, so it must not have a broker order identity.'];
        yield 'rejected with complete execution progress' => [OrderStatus::Rejected, '2026-11-09T11:00:02Z', null, ExecutionProgress::Complete, 98, $order.' is rejected, so its execution progress must be none.'];
        yield 'partial execution progress with no units executed' => [OrderStatus::Open, null, 'DEMO-BROKER-ORDER-1', ExecutionProgress::Partial, 0, $order.' has the execution progress partial, which does not match the executed quantity 0 of 98.'];
        yield 'partial execution progress with the entire quantity executed' => [OrderStatus::Open, null, 'DEMO-BROKER-ORDER-1', ExecutionProgress::Partial, 98, $order.' has the execution progress partial, which does not match the executed quantity 98 of 98.'];
        yield 'submitting with partial execution progress' => [OrderStatus::Submitting, null, null, ExecutionProgress::Partial, 12, $order.' is submitting, so its execution progress must be none.'];
        yield 'filled with partial execution progress' => [OrderStatus::Filled, '2026-11-09T11:05:00Z', 'DEMO-BROKER-ORDER-1', ExecutionProgress::Partial, 12, $order.' is filled, so its execution progress must be complete.'];
        yield 'rejected with partial execution progress' => [OrderStatus::Rejected, '2026-11-09T11:00:02Z', null, ExecutionProgress::Partial, 12, $order.' is rejected, so its execution progress must be none.'];
        yield 'open with complete execution progress and the entire quantity executed' => [OrderStatus::Open, null, 'DEMO-BROKER-ORDER-1', ExecutionProgress::Complete, 98, $order.' is open, so its execution progress must be none or partial.'];
        yield 'more than the quantity executed' => [OrderStatus::Filled, '2026-11-09T11:05:00Z', 'DEMO-BROKER-ORDER-1', ExecutionProgress::Complete, 99, $order.' has the executed quantity 99, which exceeds its quantity 98.'];
        yield 'no execution progress with units executed' => [OrderStatus::Open, null, 'DEMO-BROKER-ORDER-1', ExecutionProgress::None, 1, $order.' has the execution progress none, which does not match the executed quantity 1 of 98.'];
    }

    #[DataProvider('storedExecutionStatesTheOrderNeverProduces')]
    public function test_a_stored_execution_state_the_order_never_produces_is_refused(OrderStatus $status, ?string $endedAt, ?string $brokerOrderId, ExecutionProgress $executionProgress, int $executedQuantity, string $message): void
    {
        $this->expectException(InvalidOrderStateException::class);
        $this->expectExceptionMessage($message);

        Order::fromStoredState(new OrderId(OrderBuilder::ID), self::storedExecutionState($status, $endedAt, $brokerOrderId, $executionProgress, $executedQuantity));
    }

    /**
     * @return iterable<string, array{OrderStatus, ?string, ?string, ExecutionProgress, int, ?CancellationReason}>
     */
    public static function storedCancellationStatesTheOrderProduces(): iterable
    {
        $reason = CancellationReason::EndOfSignalValidity;
        yield 'cancelling with no execution' => [OrderStatus::Cancelling, null, 'DEMO-BROKER-ORDER-1', ExecutionProgress::None, 0, $reason];
        yield 'cancelling with partial execution progress' => [OrderStatus::Cancelling, null, 'DEMO-BROKER-ORDER-1', ExecutionProgress::Partial, 40, $reason];
        yield 'expired with no execution' => [OrderStatus::Expired, '2026-11-10T16:00:05Z', 'DEMO-BROKER-ORDER-1', ExecutionProgress::None, 0, $reason];
        yield 'expired with partial execution progress' => [OrderStatus::Expired, '2026-11-10T16:00:05Z', 'DEMO-BROKER-ORDER-1', ExecutionProgress::Partial, 40, $reason];
        yield 'filled while cancelling' => [OrderStatus::Filled, '2026-11-10T16:00:05Z', 'DEMO-BROKER-ORDER-1', ExecutionProgress::Complete, 98, $reason];
        yield 'lapsed' => [OrderStatus::Lapsed, '2026-11-10T16:00:00Z', null, ExecutionProgress::None, 0, null];
        yield 'cancelled by the broker with no execution' => [OrderStatus::Cancelled, '2026-11-09T11:05:00Z', 'DEMO-BROKER-ORDER-1', ExecutionProgress::None, 0, null];
        yield 'cancelled by the broker with partial execution progress' => [OrderStatus::Cancelled, '2026-11-09T11:05:00Z', 'DEMO-BROKER-ORDER-1', ExecutionProgress::Partial, 40, null];
        yield 'cancelling because the operator cancelled it' => [OrderStatus::Cancelling, null, 'DEMO-BROKER-ORDER-1', ExecutionProgress::Partial, 40, CancellationReason::Operator];
        yield 'cancelled after the operator cancelled it' => [OrderStatus::Cancelled, '2026-11-09T12:00:05Z', 'DEMO-BROKER-ORDER-1', ExecutionProgress::Partial, 40, CancellationReason::Operator];
        yield 'filled while the operator cancelled it' => [OrderStatus::Filled, '2026-11-09T12:00:05Z', 'DEMO-BROKER-ORDER-1', ExecutionProgress::Complete, 98, CancellationReason::Operator];
    }

    #[DataProvider('storedCancellationStatesTheOrderProduces')]
    public function test_a_stored_cancellation_state_the_order_produces_rebuilds(OrderStatus $status, ?string $endedAt, ?string $brokerOrderId, ExecutionProgress $executionProgress, int $executedQuantity, ?CancellationReason $cancellationReason): void
    {
        $state = self::storedExecutionState($status, $endedAt, $brokerOrderId, $executionProgress, $executedQuantity, $cancellationReason);

        $rebuilt = Order::fromStoredState(new OrderId(OrderBuilder::ID), $state);

        $this->assertEquals($state, $rebuilt->state());
    }

    public function test_a_cancelling_order_rebuilt_from_stored_state_records_only_the_events_of_its_later_operations(): void
    {
        $cancelling = OrderBuilder::cancelling(40);
        $rebuilt = Order::fromStoredState($cancelling->id(), $cancelling->state());
        $recorder = new TestDomainEventRecorder;

        $rebuilt->confirmCancellation(ExecutedQuantity::of(40), new DateTimeImmutable('2026-11-10T16:00:05Z'), $recorder);

        $this->assertEquals(OrderStatus::Expired, $rebuilt->state()->status);
        $events = $recorder->events();
        $this->assertCount(1, $events);
        $this->assertInstanceOf(OrderExpired::class, $events[0]);
    }

    /**
     * @return iterable<string, array{OrderStatus, ?string, ?string, ExecutionProgress, int, ?CancellationReason, string}>
     */
    public static function storedCancellationStatesTheOrderNeverProduces(): iterable
    {
        $order = 'The stored order "'.OrderBuilder::ID.'"';
        $reason = CancellationReason::EndOfSignalValidity;
        yield 'cancelling with an end time' => [OrderStatus::Cancelling, '2026-11-10T16:00:00Z', 'DEMO-BROKER-ORDER-1', ExecutionProgress::None, 0, $reason, $order.' is cancelling, so it must not have an end time.'];
        yield 'cancelling without a broker order identity' => [OrderStatus::Cancelling, null, null, ExecutionProgress::None, 0, $reason, $order.' is cancelling, so it must have a broker order identity.'];
        yield 'cancelling with complete execution progress' => [OrderStatus::Cancelling, null, 'DEMO-BROKER-ORDER-1', ExecutionProgress::Complete, 98, $reason, $order.' is cancelling, so its execution progress must be none or partial.'];
        yield 'cancelling without a cancellation reason' => [OrderStatus::Cancelling, null, 'DEMO-BROKER-ORDER-1', ExecutionProgress::None, 0, null, $order.' is cancelling, so it must have a cancellation reason.'];
        yield 'expired without an end time' => [OrderStatus::Expired, null, 'DEMO-BROKER-ORDER-1', ExecutionProgress::Partial, 40, $reason, $order.' is expired, so it must have an end time.'];
        yield 'expired without a broker order identity' => [OrderStatus::Expired, '2026-11-10T16:00:05Z', null, ExecutionProgress::Partial, 40, $reason, $order.' is expired, so it must have a broker order identity.'];
        yield 'expired with complete execution progress' => [OrderStatus::Expired, '2026-11-10T16:00:05Z', 'DEMO-BROKER-ORDER-1', ExecutionProgress::Complete, 98, $reason, $order.' is expired, so its execution progress must be none or partial.'];
        yield 'expired without a cancellation reason' => [OrderStatus::Expired, '2026-11-10T16:00:05Z', 'DEMO-BROKER-ORDER-1', ExecutionProgress::Partial, 40, null, $order.' is expired, so it must have a cancellation reason.'];
        yield 'lapsed without an end time' => [OrderStatus::Lapsed, null, null, ExecutionProgress::None, 0, null, $order.' is lapsed, so it must have an end time.'];
        yield 'lapsed with a broker order identity' => [OrderStatus::Lapsed, '2026-11-10T16:00:00Z', 'DEMO-BROKER-ORDER-1', ExecutionProgress::None, 0, null, $order.' is lapsed, so it must not have a broker order identity.'];
        yield 'lapsed with partial execution progress' => [OrderStatus::Lapsed, '2026-11-10T16:00:00Z', null, ExecutionProgress::Partial, 40, null, $order.' is lapsed, so its execution progress must be none.'];
        yield 'lapsed with a cancellation reason' => [OrderStatus::Lapsed, '2026-11-10T16:00:00Z', null, ExecutionProgress::None, 0, $reason, $order.' is lapsed, so it must not have a cancellation reason.'];
        yield 'open with a cancellation reason' => [OrderStatus::Open, null, 'DEMO-BROKER-ORDER-1', ExecutionProgress::Partial, 40, $reason, $order.' is open, so it must not have a cancellation reason.'];
        yield 'awaiting approval with a cancellation reason' => [OrderStatus::AwaitingApproval, null, null, ExecutionProgress::None, 0, $reason, $order.' is awaiting_approval, so it must not have a cancellation reason.'];
        yield 'rejected with a cancellation reason' => [OrderStatus::Rejected, '2026-11-09T11:00:02Z', null, ExecutionProgress::None, 0, $reason, $order.' is rejected, so it must not have a cancellation reason.'];
        yield 'cancelled without an end time' => [OrderStatus::Cancelled, null, 'DEMO-BROKER-ORDER-1', ExecutionProgress::Partial, 40, null, $order.' is cancelled, so it must have an end time.'];
        yield 'cancelled without a broker order identity' => [OrderStatus::Cancelled, '2026-11-09T11:05:00Z', null, ExecutionProgress::Partial, 40, null, $order.' is cancelled with a submission start time, so it must have a broker order identity.'];
        yield 'cancelled with complete execution progress' => [OrderStatus::Cancelled, '2026-11-09T11:05:00Z', 'DEMO-BROKER-ORDER-1', ExecutionProgress::Complete, 98, null, $order.' is cancelled, so its execution progress must be none or partial.'];
        yield 'cancelled for the reason end of signal validity' => [OrderStatus::Cancelled, '2026-11-09T11:05:00Z', 'DEMO-BROKER-ORDER-1', ExecutionProgress::Partial, 40, $reason, $order.' is cancelled, so its cancellation reason must not be end_of_signal_validity.'];
        yield 'expired for the reason operator' => [OrderStatus::Expired, '2026-11-10T16:00:05Z', 'DEMO-BROKER-ORDER-1', ExecutionProgress::Partial, 40, CancellationReason::Operator, $order.' is expired, so its cancellation reason must be end_of_signal_validity.'];
    }

    #[DataProvider('storedCancellationStatesTheOrderNeverProduces')]
    public function test_a_stored_cancellation_state_the_order_never_produces_is_refused(OrderStatus $status, ?string $endedAt, ?string $brokerOrderId, ExecutionProgress $executionProgress, int $executedQuantity, ?CancellationReason $cancellationReason, string $message): void
    {
        $this->expectException(InvalidOrderStateException::class);
        $this->expectExceptionMessage($message);

        Order::fromStoredState(new OrderId(OrderBuilder::ID), self::storedExecutionState($status, $endedAt, $brokerOrderId, $executionProgress, $executedQuantity, $cancellationReason));
    }

    /**
     * @return iterable<string, array{OrderStatus, ?string, ?string, ExecutionProgress, int, ?CancellationReason, ?string}>
     */
    public static function storedSubmissionStartsTheOrderProduces(): iterable
    {
        $reason = CancellationReason::EndOfSignalValidity;
        yield 'approved without a submission start time' => [OrderStatus::Approved, null, null, ExecutionProgress::None, 0, null, null];
        yield 'submitting since its submission started' => [OrderStatus::Submitting, null, null, ExecutionProgress::None, 0, null, OrderBuilder::SUBMITTED_AT];
        yield 'expired with a submission start time' => [OrderStatus::Expired, '2026-11-10T16:00:05Z', 'DEMO-BROKER-ORDER-1', ExecutionProgress::None, 0, $reason, OrderBuilder::SUBMITTED_AT];
        yield 'lapsed before its submission started' => [OrderStatus::Lapsed, '2026-11-10T16:00:00Z', null, ExecutionProgress::None, 0, null, null];
        yield 'lapsed while submitting' => [OrderStatus::Lapsed, '2026-11-10T16:00:00Z', null, ExecutionProgress::None, 0, null, OrderBuilder::SUBMITTED_AT];
        yield 'cancelled by the operator before its submission' => [OrderStatus::Cancelled, '2026-11-09T12:00:00Z', null, ExecutionProgress::None, 0, null, null];
    }

    #[DataProvider('storedSubmissionStartsTheOrderProduces')]
    public function test_a_stored_submission_start_time_the_order_produces_rebuilds(OrderStatus $status, ?string $endedAt, ?string $brokerOrderId, ExecutionProgress $executionProgress, int $executedQuantity, ?CancellationReason $cancellationReason, ?string $submissionStartedAt): void
    {
        $state = self::storedExecutionState($status, $endedAt, $brokerOrderId, $executionProgress, $executedQuantity, $cancellationReason, $submissionStartedAt);

        $rebuilt = Order::fromStoredState(new OrderId(OrderBuilder::ID), $state);

        $this->assertEquals($state, $rebuilt->state());
    }

    /**
     * @return iterable<string, array{OrderStatus, ?string, ?string, ExecutionProgress, int, ?CancellationReason, ?string, string}>
     */
    public static function storedSubmissionStartsTheOrderNeverProduces(): iterable
    {
        $order = 'The stored order "'.OrderBuilder::ID.'"';
        $reason = CancellationReason::EndOfSignalValidity;
        $startedAt = OrderBuilder::SUBMITTED_AT;
        yield 'awaiting approval with a submission start time' => [OrderStatus::AwaitingApproval, null, null, ExecutionProgress::None, 0, null, $startedAt, $order.' is awaiting_approval, so it must not have a submission start time.'];
        yield 'approved with a submission start time' => [OrderStatus::Approved, null, null, ExecutionProgress::None, 0, null, $startedAt, $order.' is approved, so it must not have a submission start time.'];
        yield 'refused by the operator with a submission start time' => [OrderStatus::RefusedByOperator, '2026-11-09T11:00:00Z', null, ExecutionProgress::None, 0, null, $startedAt, $order.' is refused_by_operator, so it must not have a submission start time.'];
        yield 'submitting without a submission start time' => [OrderStatus::Submitting, null, null, ExecutionProgress::None, 0, null, null, $order.' is submitting, so it must have a submission start time.'];
        yield 'open without a submission start time' => [OrderStatus::Open, null, 'DEMO-BROKER-ORDER-1', ExecutionProgress::None, 0, null, null, $order.' is open, so it must have a submission start time.'];
        yield 'cancelling without a submission start time' => [OrderStatus::Cancelling, null, 'DEMO-BROKER-ORDER-1', ExecutionProgress::None, 0, $reason, null, $order.' is cancelling, so it must have a submission start time.'];
        yield 'filled without a submission start time' => [OrderStatus::Filled, '2026-11-09T11:05:00Z', 'DEMO-BROKER-ORDER-1', ExecutionProgress::Complete, 98, null, null, $order.' is filled, so it must have a submission start time.'];
        yield 'cancelled without a submission start time' => [OrderStatus::Cancelled, '2026-11-09T11:05:00Z', 'DEMO-BROKER-ORDER-1', ExecutionProgress::None, 0, null, null, $order.' is cancelled without a submission start time, so it must not have a broker order identity.'];
        yield 'cancelled before its submission with partial execution progress' => [OrderStatus::Cancelled, '2026-11-09T12:00:00Z', null, ExecutionProgress::Partial, 40, null, null, $order.' is cancelled without a broker order identity, so its execution progress must be none.'];
        yield 'cancelled before its submission with a cancellation reason' => [OrderStatus::Cancelled, '2026-11-09T12:00:00Z', null, ExecutionProgress::None, 0, CancellationReason::Operator, null, $order.' is cancelled without a broker order identity, so it must not have a cancellation reason.'];
        yield 'expired without a submission start time' => [OrderStatus::Expired, '2026-11-10T16:00:05Z', 'DEMO-BROKER-ORDER-1', ExecutionProgress::None, 0, $reason, null, $order.' is expired, so it must have a submission start time.'];
        yield 'rejected without a submission start time' => [OrderStatus::Rejected, '2026-11-09T11:00:02Z', null, ExecutionProgress::None, 0, null, null, $order.' is rejected, so it must have a submission start time.'];
    }

    #[DataProvider('storedSubmissionStartsTheOrderNeverProduces')]
    public function test_a_stored_submission_start_time_the_order_never_produces_is_refused(OrderStatus $status, ?string $endedAt, ?string $brokerOrderId, ExecutionProgress $executionProgress, int $executedQuantity, ?CancellationReason $cancellationReason, ?string $submissionStartedAt, string $message): void
    {
        $this->expectException(InvalidOrderStateException::class);
        $this->expectExceptionMessage($message);

        Order::fromStoredState(new OrderId(OrderBuilder::ID), self::storedExecutionState($status, $endedAt, $brokerOrderId, $executionProgress, $executedQuantity, $cancellationReason, $submissionStartedAt));
    }

    /**
     * The state of the order awaiting approval from the builder, with another status and end time.
     */
    private static function storedState(OrderStatus $status, ?string $endedAt): OrderStateDto
    {
        return self::storedExecutionState($status, $endedAt, null, ExecutionProgress::None, 0);
    }

    /**
     * The state of the order awaiting approval from the builder, whose quantity is 98, with another status, end
     * time, broker order identity, execution progress, cancellation reason, and submission start time. Unless given,
     * the submission start time is that of the builder for a status that only a submitted order reaches.
     */
    private static function storedExecutionState(
        OrderStatus $status,
        ?string $endedAt,
        ?string $brokerOrderId,
        ExecutionProgress $executionProgress,
        int $executedQuantity,
        ?CancellationReason $cancellationReason = null,
        ?string $submissionStartedAt = self::SUBMISSION_START_OF_THE_STATUS,
    ): OrderStateDto {
        $state = OrderBuilder::awaitingApproval()->state();
        if ($submissionStartedAt === self::SUBMISSION_START_OF_THE_STATUS) {
            $submitted = ! in_array($status, [OrderStatus::AwaitingApproval, OrderStatus::Approved, OrderStatus::RefusedByOperator, OrderStatus::Lapsed], true);
            $submissionStartedAt = $submitted ? OrderBuilder::SUBMITTED_AT : null;
        }

        return new OrderStateDto(
            $state->tradeSignalId,
            $state->investmentConfigurationId,
            $status,
            $brokerOrderId === null ? null : new BrokerOrderId($brokerOrderId),
            $executionProgress,
            ExecutedQuantity::of($executedQuantity),
            $cancellationReason,
            $state->direction,
            $state->instrument,
            $state->limitPrice,
            $state->quantity,
            $state->settings,
            $state->createdAt,
            $submissionStartedAt === null ? null : new DateTimeImmutable($submissionStartedAt),
            $endedAt === null ? null : new DateTimeImmutable($endedAt),
            $state->version,
        );
    }
}
