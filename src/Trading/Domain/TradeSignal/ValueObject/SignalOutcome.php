<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Domain\TradeSignal\ValueObject;

use DateTimeImmutable;
use TradeManeuver\Trading\Domain\Order\ValueObject\ExecutedQuantity;
use TradeManeuver\Trading\Domain\TradeSignal\Enum\DeclineReason;
use TradeManeuver\Trading\Domain\TradeSignal\Enum\SignalOutcomeType;

/**
 * The terminal result of processing a trade signal. Its identity and time stay the same whenever it is reported again.
 * A signal rejection lists its contract violations, a signal decline gives its reason, and an order fill and an order
 * expiry the executed quantity; an order rejection has none of these.
 */
final readonly class SignalOutcome
{
    private function __construct(
        public SignalOutcomeId $id,
        public SignalOutcomeType $type,
        public DateTimeImmutable $occurredAt,
        public ?ContractViolations $violations,
        public ?DeclineReason $reason,
        public ?ExecutedQuantity $executedQuantity = null,
    ) {}

    public static function rejection(SignalOutcomeId $id, ContractViolations $violations, DateTimeImmutable $occurredAt): self
    {
        return new self($id, SignalOutcomeType::SignalRejected, $occurredAt, $violations, null);
    }

    public static function decline(SignalOutcomeId $id, DeclineReason $reason, DateTimeImmutable $occurredAt): self
    {
        return new self($id, SignalOutcomeType::SignalDeclined, $occurredAt, null, $reason);
    }

    public static function orderRejected(SignalOutcomeId $id, DateTimeImmutable $occurredAt): self
    {
        return new self($id, SignalOutcomeType::OrderRejected, $occurredAt, null, null);
    }

    public static function orderFilled(SignalOutcomeId $id, ExecutedQuantity $executedQuantity, DateTimeImmutable $occurredAt): self
    {
        return new self($id, SignalOutcomeType::OrderFilled, $occurredAt, null, null, $executedQuantity);
    }

    public static function orderExpired(SignalOutcomeId $id, ExecutedQuantity $executedQuantity, DateTimeImmutable $occurredAt): self
    {
        return new self($id, SignalOutcomeType::OrderExpired, $occurredAt, null, null, $executedQuantity);
    }

    public static function orderCancelled(SignalOutcomeId $id, ExecutedQuantity $executedQuantity, DateTimeImmutable $occurredAt): self
    {
        return new self($id, SignalOutcomeType::OrderCancelled, $occurredAt, null, null, $executedQuantity);
    }
}
