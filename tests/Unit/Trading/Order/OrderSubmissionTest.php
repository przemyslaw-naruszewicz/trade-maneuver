<?php

declare(strict_types=1);

namespace Tests\Unit\Trading\Order;

use Closure;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Trading\Order\Support\OrderBuilder;
use Tests\Unit\Trading\Support\TestDomainEventRecorder;
use Tests\Unit\Trading\TradeSignal\Support\TradeSignalBuilder;
use TradeManeuver\Trading\Domain\Order\Enum\ExecutionProgress;
use TradeManeuver\Trading\Domain\Order\Enum\OrderStatus;
use TradeManeuver\Trading\Domain\Order\Event\OrderAccepted;
use TradeManeuver\Trading\Domain\Order\Event\OrderSubmissionStarted;
use TradeManeuver\Trading\Domain\Order\Exception\InvalidOrderTransitionException;
use TradeManeuver\Trading\Domain\Order\Order;
use TradeManeuver\Trading\Domain\Order\ValueObject\BrokerOrderId;

/**
 * Submission of an approved order: the submission intent makes it submitting, and the broker's acceptance makes it
 * open under the broker order identity.
 */
final class OrderSubmissionTest extends TestCase
{
    private const string STARTED_AT = '2026-11-09T11:00:01.250000Z';

    private const string ACCEPTED_AT = '2026-11-09T11:00:02.500000Z';

    private const string BROKER_ORDER_ID = 'DEMO-BROKER-ORDER-1';

    public function test_starting_the_submission_of_an_approved_order_makes_it_submitting_and_returns_what_the_broker_receives(): void
    {
        $order = OrderBuilder::approved();
        $recorder = new TestDomainEventRecorder;

        $submission = $order->startSubmission(new DateTimeImmutable(self::STARTED_AT), $recorder);

        $state = $order->state();
        $this->assertSame(OrderStatus::Submitting, $state->status);
        $this->assertNull($state->brokerOrderId);
        $this->assertNull($state->endedAt, 'A submitting order has not ended.');
        $this->assertSame(self::STARTED_AT, $state->submissionStartedAt?->format('Y-m-d\TH:i:s.u\Z'), 'The order was expected to keep the time its submission started.');
        $this->assertSame('tm-'.OrderBuilder::ID, $submission->clientOrderId->toString());
        $this->assertSame('DEMO-ACCOUNT-1', $submission->brokerageAccount->identifier());
        $this->assertSame('DEMO_A', $submission->instrument->symbol());
        $this->assertSame('DEMO', $submission->instrument->mic()->code());
        $this->assertSame(95, $submission->quantity->units());
        $this->assertSame('10.50', $submission->limitPrice->amount());
        $this->assertSame('EUR', $submission->limitPrice->currencyCode());
        $events = $recorder->events();
        $this->assertCount(1, $events);
        $event = $events[0];
        $this->assertInstanceOf(OrderSubmissionStarted::class, $event);
        $this->assertSame(OrderBuilder::ID, $event->id->toString());
        $this->assertSame(TradeSignalBuilder::ID, $event->tradeSignalId->toString());
        $this->assertSame('tm-'.OrderBuilder::ID, $event->clientOrderId->toString());
        $this->assertSame(self::STARTED_AT, $event->startedAt->format('Y-m-d\TH:i:s.u\Z'));
    }

    public function test_the_broker_acceptance_of_a_submitting_order_makes_it_open_under_the_broker_order_identity(): void
    {
        $order = OrderBuilder::approved();
        $order->startSubmission(new DateTimeImmutable(self::STARTED_AT), new TestDomainEventRecorder);
        $recorder = new TestDomainEventRecorder;

        $order->accept(new BrokerOrderId(self::BROKER_ORDER_ID), new DateTimeImmutable(self::ACCEPTED_AT), $recorder);

        $state = $order->state();
        $this->assertSame(OrderStatus::Open, $state->status);
        $this->assertSame(self::BROKER_ORDER_ID, $state->brokerOrderId?->toString());
        $this->assertSame(ExecutionProgress::None, $state->executionProgress);
        $this->assertSame(0, $state->executedQuantity->units());
        $this->assertNull($state->endedAt, 'An open order has not ended.');
        $events = $recorder->events();
        $this->assertCount(1, $events);
        $event = $events[0];
        $this->assertInstanceOf(OrderAccepted::class, $event);
        $this->assertSame(OrderBuilder::ID, $event->id->toString());
        $this->assertSame(TradeSignalBuilder::ID, $event->tradeSignalId->toString());
        $this->assertSame('tm-'.OrderBuilder::ID, $event->clientOrderId->toString());
        $this->assertSame(self::BROKER_ORDER_ID, $event->brokerOrderId->toString());
        $this->assertSame(self::ACCEPTED_AT, $event->acceptedAt->format('Y-m-d\TH:i:s.u\Z'));
    }

    /**
     * @return iterable<string, array{Closure(): Order}>
     */
    public static function ordersThatAreNotApproved(): iterable
    {
        yield 'awaiting approval' => [static fn (): Order => OrderBuilder::awaitingApproval()];
        yield 'submitting' => [static fn (): Order => OrderBuilder::submitting()];
        yield 'open' => [static fn (): Order => OrderBuilder::open()];
        yield 'refused by the operator' => [static fn (): Order => OrderBuilder::refused()];
    }

    /**
     * @param  Closure(): Order  $order
     */
    #[DataProvider('ordersThatAreNotApproved')]
    public function test_only_an_approved_order_can_start_its_submission(Closure $order): void
    {
        $order = $order();
        $before = $order->state();
        $recorder = new TestDomainEventRecorder;

        try {
            $order->startSubmission(new DateTimeImmutable(self::STARTED_AT), $recorder);
            $this->fail('Only an approved order was expected to start its submission.');
        } catch (InvalidOrderTransitionException $refusal) {
            $this->assertSame(sprintf('Only an approved order can be submitted, and the order "%s" is %s.', OrderBuilder::ID, $before->status->value), $refusal->getMessage());
        }

        $this->assertEquals($before, $order->state());
        $this->assertSame([], $recorder->events());
    }

    /**
     * @return iterable<string, array{Closure(): Order}>
     */
    public static function ordersThatAreNotSubmitting(): iterable
    {
        yield 'approved' => [static fn (): Order => OrderBuilder::approved()];
        yield 'open' => [static fn (): Order => OrderBuilder::open()];
    }

    /**
     * @param  Closure(): Order  $order
     */
    #[DataProvider('ordersThatAreNotSubmitting')]
    public function test_only_a_submitting_order_can_be_accepted(Closure $order): void
    {
        $order = $order();
        $before = $order->state();
        $recorder = new TestDomainEventRecorder;

        try {
            $order->accept(new BrokerOrderId('DEMO-BROKER-ORDER-2'), new DateTimeImmutable(self::ACCEPTED_AT), $recorder);
            $this->fail('Only a submitting order was expected to be accepted.');
        } catch (InvalidOrderTransitionException $refusal) {
            $this->assertSame(sprintf('Only a submitting order can be accepted by the broker, and the order "%s" is %s.', OrderBuilder::ID, $before->status->value), $refusal->getMessage());
        }

        $this->assertEquals($before, $order->state());
        $this->assertSame([], $recorder->events());
    }
}
