<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Domain\Order\Event;

use DateTimeImmutable;
use TradeManeuver\Trading\Domain\Order\Enum\CancellationReason;
use TradeManeuver\Trading\Domain\Order\ValueObject\BrokerOrderId;
use TradeManeuver\Trading\Domain\Order\ValueObject\ClientOrderId;
use TradeManeuver\Trading\Domain\Order\ValueObject\ExecutedQuantity;
use TradeManeuver\Trading\Domain\Order\ValueObject\OrderId;
use TradeManeuver\Trading\Domain\TradeSignal\ValueObject\TradeSignalId;

/**
 * An order ended as cancelled with the quantity the broker executed, which may be zero: the operator cancelled it
 * before its submission, the broker confirmed the cancellation that the operator requested, or the broker cancelled it
 * on its own.
 */
final readonly class OrderCancelled
{
    public function __construct(
        public OrderId $id,
        public TradeSignalId $tradeSignalId,
        // Null for an order the operator cancelled before its submission, which never reached the broker.
        public ?ClientOrderId $clientOrderId,
        public ?BrokerOrderId $brokerOrderId,
        public ExecutedQuantity $executedQuantity,
        public DateTimeImmutable $cancelledAt,
        // Why Trade Maneuver cancelled the order; null when the broker cancelled it on its own.
        public ?CancellationReason $reason,
    ) {}
}
