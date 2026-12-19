<?php

declare(strict_types=1);

namespace Tests\Unit\Trading\Order\Support;

use DateTimeImmutable;
use Tests\Unit\Trading\InvestmentConfiguration\Support\InvestmentConfigurationBuilder;
use Tests\Unit\Trading\Support\TestDomainEventRecorder;
use Tests\Unit\Trading\TradeSignal\Support\TradeSignalBuilder;
use TradeManeuver\Trading\Domain\DomainEventRecorderInterface;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\ValueObject\BrokerageAccount;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\ValueObject\InvestmentConfigurationCurrency;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\ValueObject\InvestmentConfigurationId;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\ValueObject\LimitPriceTolerance;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\ValueObject\OrderAmount;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\ValueObject\OrderSettings;
use TradeManeuver\Trading\Domain\Order\Order;
use TradeManeuver\Trading\Domain\Order\ValueObject\BrokerOrderId;
use TradeManeuver\Trading\Domain\Order\ValueObject\ExecutedQuantity;
use TradeManeuver\Trading\Domain\Order\ValueObject\LimitPrice;
use TradeManeuver\Trading\Domain\Order\ValueObject\OrderId;
use TradeManeuver\Trading\Domain\Order\ValueObject\OrderRejection;
use TradeManeuver\Trading\Domain\TradeSignal\ValueObject\SignalOutcomeId;

/**
 * Creates orders on the fictional instrument DEMO_A at the fictional exchange DEMO, through the trade signal they
 * belong to.
 */
final class OrderBuilder
{
    public const string ID = '019a5a6e-0000-7000-8000-0000000000c1';

    public const string CREATED_AT = '2026-11-09T10:00:00.500000Z';

    public const string APPROVED_AT = '2026-11-09T11:00:00Z';

    public const string SUBMITTED_AT = '2026-11-09T11:00:01Z';

    public const string ACCEPTED_AT = '2026-11-09T11:00:02Z';

    public const string BROKER_ORDER_ID = 'DEMO-BROKER-ORDER-1';

    public const string CANCELLATION_STARTED_AT = '2026-11-10T16:00:00.250000Z';

    public const string OPERATOR_CANCELLED_AT = '2026-11-09T12:00:00.250000Z';

    public static function settings(string $orderAmount = '1000.00', string $limitPriceTolerance = '2.00'): OrderSettings
    {
        return new OrderSettings(
            OrderAmount::of($orderAmount, 'EUR'),
            LimitPriceTolerance::fromPercentage($limitPriceTolerance),
            InvestmentConfigurationCurrency::fromCode('EUR'),
            new BrokerageAccount('DEMO-ACCOUNT-1'),
        );
    }

    /**
     * The order of a trade signal with the reference price 10.00 EUR, under the settings 1000.00 EUR and 2 %: the
     * limit price 10.20 EUR and the quantity 98. The creation records OrderCreated into the recorder given, or into a
     * recorder of its own.
     */
    public static function awaitingApproval(string $id = self::ID, DomainEventRecorderInterface $recorder = new TestDomainEventRecorder): Order
    {
        $order = TradeSignalBuilder::received(referencePrice: '10.00')->createOrder(
            new OrderId($id),
            new InvestmentConfigurationId(InvestmentConfigurationBuilder::ID),
            self::settings(),
            new SignalOutcomeId(TradeSignalBuilder::OUTCOME_ID),
            new DateTimeImmutable(self::CREATED_AT),
            $recorder,
        );
        assert($order instanceof Order);

        return $order;
    }

    /**
     * The order awaiting approval, approved at the new limit price 10.50 EUR, which gives the quantity 95.
     */
    public static function approved(string $id = self::ID): Order
    {
        $order = self::awaitingApproval($id);
        $order->approve(LimitPrice::of('10.50', 'EUR'), new DateTimeImmutable(TradeSignalBuilder::VALID_UNTIL), new DateTimeImmutable(self::APPROVED_AT), new TestDomainEventRecorder);

        return $order;
    }

    /**
     * The approved order, whose submission has started.
     */
    public static function submitting(string $id = self::ID): Order
    {
        $order = self::approved($id);
        $order->startSubmission(new DateTimeImmutable(self::SUBMITTED_AT), new TestDomainEventRecorder);

        return $order;
    }

    /**
     * The submitting order, accepted by the broker under the broker order identity of the builder.
     */
    public static function open(string $id = self::ID): Order
    {
        $order = self::submitting($id);
        $order->accept(new BrokerOrderId(self::BROKER_ORDER_ID), new DateTimeImmutable(self::ACCEPTED_AT), new TestDomainEventRecorder);

        return $order;
    }

    /**
     * The open order, with the executed quantity given, cancelling because its signal validity ended.
     */
    public static function cancelling(int $executedQuantity = 0, string $id = self::ID): Order
    {
        $order = self::open($id);
        if ($executedQuantity > 0) {
            $order->recordFill(ExecutedQuantity::of($executedQuantity), new DateTimeImmutable(self::ACCEPTED_AT), new TestDomainEventRecorder);
        }
        $order->endSignalValidity(new DateTimeImmutable(TradeSignalBuilder::VALID_UNTIL), new DateTimeImmutable(self::CANCELLATION_STARTED_AT), new TestDomainEventRecorder);

        return $order;
    }

    /**
     * The open order, with the executed quantity given, cancelling because the operator cancelled it.
     */
    public static function cancellingByOperator(int $executedQuantity = 0, string $id = self::ID): Order
    {
        $order = self::open($id);
        if ($executedQuantity > 0) {
            $order->recordFill(ExecutedQuantity::of($executedQuantity), new DateTimeImmutable(self::ACCEPTED_AT), new TestDomainEventRecorder);
        }
        $order->cancel(new DateTimeImmutable(TradeSignalBuilder::VALID_UNTIL), new DateTimeImmutable(self::OPERATOR_CANCELLED_AT), new TestDomainEventRecorder);

        return $order;
    }

    /**
     * The submitting order, rejected by the broker.
     */
    public static function rejected(string $id = self::ID): Order
    {
        $order = self::submitting($id);
        $order->reject(new OrderRejection('The simulated broker rejects every order for this instrument.'), new DateTimeImmutable(self::ACCEPTED_AT), new TestDomainEventRecorder);

        return $order;
    }

    public static function refused(string $id = self::ID): Order
    {
        $order = self::awaitingApproval($id);
        $order->refuse(new DateTimeImmutable(self::APPROVED_AT), new TestDomainEventRecorder);

        return $order;
    }
}
