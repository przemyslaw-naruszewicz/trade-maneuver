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
use TradeManeuver\Trading\Domain\Order\Enum\OrderStatus;
use TradeManeuver\Trading\Domain\Order\Event\OrderApproved;
use TradeManeuver\Trading\Domain\Order\Event\OrderCreated;
use TradeManeuver\Trading\Domain\Order\Event\OrderRefused;
use TradeManeuver\Trading\Domain\Order\Exception\InvalidOrderStateException;
use TradeManeuver\Trading\Domain\Order\Order;
use TradeManeuver\Trading\Domain\Order\ValueObject\LimitPrice;
use TradeManeuver\Trading\Domain\Order\ValueObject\OrderId;
use TradeManeuver\Trading\Domain\Order\ValueObject\OrderQuantity;

final class OrderStateTest extends TestCase
{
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

    /**
     * The state of the order awaiting approval from the builder, with another status and end time.
     */
    private static function storedState(OrderStatus $status, ?string $endedAt): OrderStateDto
    {
        $state = OrderBuilder::awaitingApproval()->state();

        return new OrderStateDto(
            $state->tradeSignalId,
            $state->investmentConfigurationId,
            $status,
            $state->brokerOrderId,
            $state->executionProgress,
            $state->executedQuantity,
            $state->direction,
            $state->instrument,
            $state->limitPrice,
            $state->quantity,
            $state->settings,
            $state->createdAt,
            $endedAt === null ? null : new DateTimeImmutable($endedAt),
            $state->version,
        );
    }
}
