<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Domain\TradeSignal;

use DateTimeImmutable;
use TradeManeuver\Trading\Domain\DomainEventRecorderInterface;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\ValueObject\AnalyticsApplicationId;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\ValueObject\InvestmentConfigurationCurrency;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\ValueObject\InvestmentConfigurationId;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\ValueObject\InvestmentConfigurationRef;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\ValueObject\OrderSettings;
use TradeManeuver\Trading\Domain\Order\Enum\OrderStatus;
use TradeManeuver\Trading\Domain\Order\Order;
use TradeManeuver\Trading\Domain\Order\ValueObject\ExecutedQuantity;
use TradeManeuver\Trading\Domain\Order\ValueObject\LimitPrice;
use TradeManeuver\Trading\Domain\Order\ValueObject\OrderId;
use TradeManeuver\Trading\Domain\TradeSignal\Dto\TradeSignalStateDto;
use TradeManeuver\Trading\Domain\TradeSignal\Enum\DeclineReason;
use TradeManeuver\Trading\Domain\TradeSignal\Enum\Direction;
use TradeManeuver\Trading\Domain\TradeSignal\Enum\SignalOutcomeType;
use TradeManeuver\Trading\Domain\TradeSignal\Event\TradeSignalDeclined;
use TradeManeuver\Trading\Domain\TradeSignal\Event\TradeSignalOrderEnded;
use TradeManeuver\Trading\Domain\TradeSignal\Event\TradeSignalReceived;
use TradeManeuver\Trading\Domain\TradeSignal\Event\TradeSignalRejected;
use TradeManeuver\Trading\Domain\TradeSignal\Exception\InvalidTradeSignalStateException;
use TradeManeuver\Trading\Domain\TradeSignal\ValueObject\ContractViolation;
use TradeManeuver\Trading\Domain\TradeSignal\ValueObject\ContractViolations;
use TradeManeuver\Trading\Domain\TradeSignal\ValueObject\Instrument;
use TradeManeuver\Trading\Domain\TradeSignal\ValueObject\InstrumentListing;
use TradeManeuver\Trading\Domain\TradeSignal\ValueObject\SignalOutcome;
use TradeManeuver\Trading\Domain\TradeSignal\ValueObject\SignalOutcomeId;
use TradeManeuver\Trading\Domain\TradeSignal\ValueObject\TradeSignalContent;
use TradeManeuver\Trading\Domain\TradeSignal\ValueObject\TradeSignalId;

final class TradeSignal
{
    /**
     * @throws InvalidTradeSignalStateException
     */
    private function __construct(
        private readonly TradeSignalId $id,
        private readonly AnalyticsApplicationId $source,
        private readonly DateTimeImmutable $receivedAt,
        private readonly ?TradeSignalContent $content,
        private ?SignalOutcome $outcome,
    ) {
        if ($content === null && $outcome === null) {
            throw new InvalidTradeSignalStateException('A trade signal without valid content must have a signal outcome.');
        }
    }

    /**
     * Stores a valid trade signal, which then awaits evaluation, and records `TradeSignalReceived`.
     */
    public static function receive(
        TradeSignalId $id,
        AnalyticsApplicationId $source,
        TradeSignalContent $content,
        DateTimeImmutable $receivedAt,
        DomainEventRecorderInterface $recorder,
    ): self {
        $tradeSignal = new self($id, $source, $receivedAt, $content, null);
        $recorder->record(new TradeSignalReceived($id, $source, $content, $receivedAt));

        return $tradeSignal;
    }

    /**
     * Ends a trade signal whose message violates the contract with the signal outcome `SignalRejected`, and records
     * `TradeSignalRejected`.
     */
    public static function reject(
        TradeSignalId $id,
        AnalyticsApplicationId $source,
        ContractViolations $violations,
        SignalOutcomeId $outcomeId,
        DateTimeImmutable $rejectedAt,
        DomainEventRecorderInterface $recorder,
    ): self {
        $outcome = SignalOutcome::rejection($outcomeId, $violations, $rejectedAt);
        $tradeSignal = new self($id, $source, $rejectedAt, null, $outcome);
        $recorder->record(new TradeSignalRejected($id, $source, $outcome, $violations));

        return $tradeSignal;
    }

    /**
     * Rebuilds a stored trade signal without recording domain events. Only a signal rejection ends a trade signal
     * without valid content; one with content can end with any signal outcome, a signal rejection included, because
     * the instrument check can find a contract violation.
     *
     * @throws InvalidTradeSignalStateException when the stored state is one the trade signal's behavior never produces
     */
    public static function fromStoredState(TradeSignalId $id, TradeSignalStateDto $state): self
    {
        if ($state->content === null && $state->outcome !== null && $state->outcome->type !== SignalOutcomeType::SignalRejected) {
            throw new InvalidTradeSignalStateException(sprintf(
                'The stored trade signal "%s" has no valid content, so its signal outcome must be a signal rejection.',
                $id->toString(),
            ));
        }

        return new self($id, $state->source, $state->receivedAt, $state->content, $state->outcome);
    }

    public function id(): TradeSignalId
    {
        return $this->id;
    }

    public function state(): TradeSignalStateDto
    {
        return new TradeSignalStateDto($this->source, $this->receivedAt, $this->content, $this->outcome);
    }

    /**
     * The evaluation checks that need no broker, in this order: a trade signal whose validity has ended by the time of
     * evaluation ends with `SignalDeclined` and the reason `SignalExpired`, and a short one with the reason
     * `UnsupportedDirection`. A decline records `TradeSignalDeclined`. A trade signal that passes both awaits the
     * instrument checks and records nothing.
     *
     * @throws InvalidTradeSignalStateException when the trade signal already has a signal outcome
     */
    public function evaluateValidityAndDirection(
        SignalOutcomeId $outcomeId,
        DateTimeImmutable $evaluatedAt,
        DomainEventRecorderInterface $recorder,
    ): void {
        $content = $this->contentAwaitingEvaluation();

        if ($evaluatedAt >= $content->validUntil->dateTime()) {
            $this->decline(DeclineReason::SignalExpired, $outcomeId, $evaluatedAt, $recorder);
        } elseif ($content->direction === Direction::Short) {
            $this->decline(DeclineReason::UnsupportedDirection, $outcomeId, $evaluatedAt, $recorder);
        }
    }

    /**
     * The checks of the instrument as the broker lists it, given as null when the broker does not know it. An unknown
     * or unavailable instrument ends the trade signal with `SignalDeclined` and the reason `InstrumentUnavailable`. A
     * reference price in a currency other than the instrument's quote currency then ends it with `SignalRejected`, a
     * contract violation that only the broker's listing reveals. Last, an instrument quoted in a currency other than
     * the investment configuration's ends it with `SignalDeclined` and the reason `UnsupportedCurrency`. A decline
     * records `TradeSignalDeclined` and a rejection `TradeSignalRejected`. A trade signal that passes them awaits order
     * creation and records nothing.
     *
     * @throws InvalidTradeSignalStateException when the trade signal already has a signal outcome
     */
    public function checkInstrument(
        ?InstrumentListing $listing,
        InvestmentConfigurationCurrency $investmentConfigurationCurrency,
        SignalOutcomeId $outcomeId,
        DateTimeImmutable $checkedAt,
        DomainEventRecorderInterface $recorder,
    ): void {
        $content = $this->contentAwaitingEvaluation();

        if ($listing === null || ! $listing->isAvailable()) {
            $this->decline(DeclineReason::InstrumentUnavailable, $outcomeId, $checkedAt, $recorder);
        } elseif ($content->referencePrice->currencyCode() !== $listing->quoteCurrency()->getCurrencyCode()) {
            $this->rejectAtEvaluation(ContractViolations::of(new ContractViolation(
                'referencePrice.currency',
                sprintf('The reference price currency must be the instrument\'s quote currency %s.', $listing->quoteCurrency()->getCurrencyCode()),
            )), $outcomeId, $checkedAt, $recorder);
        } elseif (! $listing->quoteCurrency()->isEqualTo($investmentConfigurationCurrency->currency())) {
            $this->decline(DeclineReason::UnsupportedCurrency, $outcomeId, $checkedAt, $recorder);
        }
    }

    /**
     * Creates the order that a trade signal which passed evaluation leads to, priced and sized from the investment
     * configuration's order settings, which records `OrderCreated`. When the order amount cannot buy one unit at the
     * limit price, there is no order: the trade signal ends with `SignalDeclined` and the reason `OrderAmountTooSmall`,
     * and records `TradeSignalDeclined`.
     *
     * @return Order|null the order awaiting approval, or null when the trade signal is declined
     *
     * @throws InvalidTradeSignalStateException when the trade signal already has a signal outcome
     */
    public function createOrder(
        OrderId $orderId,
        InvestmentConfigurationId $investmentConfigurationId,
        OrderSettings $settings,
        SignalOutcomeId $outcomeId,
        DateTimeImmutable $createdAt,
        DomainEventRecorderInterface $recorder,
    ): ?Order {
        $content = $this->contentAwaitingEvaluation();
        $order = Order::createAwaitingApproval(
            $orderId,
            $this->id,
            $investmentConfigurationId,
            $content->instrument,
            LimitPrice::proposedFor($content->referencePrice, $settings->limitPriceTolerance),
            $settings,
            $createdAt,
            $recorder,
        );
        if ($order === null) {
            $this->decline(DeclineReason::OrderAmountTooSmall, $outcomeId, $createdAt, $recorder);
        }

        return $order;
    }

    /**
     * Ends the trade signal with the signal outcome of its order's terminal status: an order refused by the operator
     * declines it with the reason `RefusedByOperator`, and a lapsed order with the reason `SignalExpired`; both record
     * `TradeSignalDeclined`. An order the broker rejected ends it with `OrderRejected`, a filled order with
     * `OrderFilled` and the executed quantity, an expired order with `OrderExpired`, and an order the operator or the
     * broker cancelled with `OrderCancelled`, each with the executed quantity, which may be zero; these record `TradeSignalOrderEnded`.
     *
     * @throws InvalidTradeSignalStateException when the trade signal already has a signal outcome, or when the status
     *                                          is not a terminal status with a signal outcome
     */
    public function endAfterOrder(
        OrderStatus $orderStatus,
        ExecutedQuantity $executedQuantity,
        SignalOutcomeId $outcomeId,
        DateTimeImmutable $endedAt,
        DomainEventRecorderInterface $recorder,
    ): void {
        $this->contentAwaitingEvaluation();

        match ($orderStatus) {
            OrderStatus::RefusedByOperator => $this->decline(DeclineReason::RefusedByOperator, $outcomeId, $endedAt, $recorder),
            OrderStatus::Rejected => $this->endWithOrderOutcome(SignalOutcome::orderRejected($outcomeId, $endedAt), $executedQuantity, $recorder),
            OrderStatus::Filled => $this->endWithOrderOutcome(SignalOutcome::orderFilled($outcomeId, $executedQuantity, $endedAt), $executedQuantity, $recorder),
            OrderStatus::Lapsed => $this->decline(DeclineReason::SignalExpired, $outcomeId, $endedAt, $recorder),
            OrderStatus::Expired => $this->endWithOrderOutcome(SignalOutcome::orderExpired($outcomeId, $executedQuantity, $endedAt), $executedQuantity, $recorder),
            OrderStatus::Cancelled => $this->endWithOrderOutcome(SignalOutcome::orderCancelled($outcomeId, $executedQuantity, $endedAt), $executedQuantity, $recorder),
            default => throw new InvalidTradeSignalStateException(sprintf('An order that is %s gives its trade signal no signal outcome.', $orderStatus->value)),
        };
    }

    /**
     * The instrument that the broker checks.
     *
     * @throws InvalidTradeSignalStateException when the trade signal has no valid content
     */
    public function instrument(): Instrument
    {
        return $this->validContent()->instrument;
    }

    /**
     * The time until which the trade signal may lead to trading.
     *
     * @throws InvalidTradeSignalStateException when the trade signal has no valid content
     */
    public function validUntil(): DateTimeImmutable
    {
        return $this->validContent()->validUntil->dateTime();
    }

    /**
     * The investment configuration that the trade signal addresses.
     *
     * @throws InvalidTradeSignalStateException when the trade signal has no valid content
     */
    public function investmentConfigurationRef(): InvestmentConfigurationRef
    {
        return $this->validContent()->investmentConfigurationRef;
    }

    public function awaitsEvaluation(): bool
    {
        return $this->outcome === null;
    }

    /**
     * The stored signal outcome, which a duplicate delivery receives again.
     */
    public function outcome(): ?SignalOutcome
    {
        return $this->outcome;
    }

    /**
     * @throws InvalidTradeSignalStateException
     */
    private function contentAwaitingEvaluation(): TradeSignalContent
    {
        if ($this->outcome !== null) {
            throw new InvalidTradeSignalStateException('Only a trade signal that awaits evaluation can be evaluated.');
        }

        return $this->validContent();
    }

    /**
     * @throws InvalidTradeSignalStateException
     */
    private function validContent(): TradeSignalContent
    {
        if ($this->content === null) {
            throw new InvalidTradeSignalStateException('A rejected trade signal without valid content has no instrument.');
        }

        return $this->content;
    }

    private function rejectAtEvaluation(
        ContractViolations $violations,
        SignalOutcomeId $outcomeId,
        DateTimeImmutable $rejectedAt,
        DomainEventRecorderInterface $recorder,
    ): void {
        $this->outcome = SignalOutcome::rejection($outcomeId, $violations, $rejectedAt);
        $recorder->record(new TradeSignalRejected($this->id, $this->source, $this->outcome, $violations));
    }

    private function endWithOrderOutcome(SignalOutcome $outcome, ExecutedQuantity $executedQuantity, DomainEventRecorderInterface $recorder): void
    {
        $this->outcome = $outcome;
        $recorder->record(new TradeSignalOrderEnded($this->id, $this->source, $outcome, $executedQuantity));
    }

    private function decline(
        DeclineReason $reason,
        SignalOutcomeId $outcomeId,
        DateTimeImmutable $declinedAt,
        DomainEventRecorderInterface $recorder,
    ): void {
        $this->outcome = SignalOutcome::decline($outcomeId, $reason, $declinedAt);
        $recorder->record(new TradeSignalDeclined($this->id, $this->source, $this->outcome, $reason));
    }
}
