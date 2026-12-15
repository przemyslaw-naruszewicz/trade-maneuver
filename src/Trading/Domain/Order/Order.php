<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Domain\Order;

use DateTimeImmutable;
use TradeManeuver\Trading\Domain\DomainEventRecorderInterface;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\ValueObject\InvestmentConfigurationId;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\ValueObject\OrderSettings;
use TradeManeuver\Trading\Domain\Order\Dto\OrderStateDto;
use TradeManeuver\Trading\Domain\Order\Enum\CancellationReason;
use TradeManeuver\Trading\Domain\Order\Enum\ExecutionProgress;
use TradeManeuver\Trading\Domain\Order\Enum\OrderDirection;
use TradeManeuver\Trading\Domain\Order\Enum\OrderStatus;
use TradeManeuver\Trading\Domain\Order\Enum\StatusAtBroker;
use TradeManeuver\Trading\Domain\Order\Event\OrderAccepted;
use TradeManeuver\Trading\Domain\Order\Event\OrderApproved;
use TradeManeuver\Trading\Domain\Order\Event\OrderCancellationStarted;
use TradeManeuver\Trading\Domain\Order\Event\OrderCancelled;
use TradeManeuver\Trading\Domain\Order\Event\OrderCreated;
use TradeManeuver\Trading\Domain\Order\Event\OrderExpired;
use TradeManeuver\Trading\Domain\Order\Event\OrderFilled;
use TradeManeuver\Trading\Domain\Order\Event\OrderLapsed;
use TradeManeuver\Trading\Domain\Order\Event\OrderPartlyFilled;
use TradeManeuver\Trading\Domain\Order\Event\OrderRefused;
use TradeManeuver\Trading\Domain\Order\Event\OrderRejected;
use TradeManeuver\Trading\Domain\Order\Event\OrderSubmissionStarted;
use TradeManeuver\Trading\Domain\Order\Exception\ApprovalLeavesZeroQuantityException;
use TradeManeuver\Trading\Domain\Order\Exception\InvalidOrderStateException;
use TradeManeuver\Trading\Domain\Order\Exception\InvalidOrderTransitionException;
use TradeManeuver\Trading\Domain\Order\Exception\InvalidOrderValueException;
use TradeManeuver\Trading\Domain\Order\Exception\OrderNotAwaitingApprovalException;
use TradeManeuver\Trading\Domain\Order\Exception\SignalValidityEndedException;
use TradeManeuver\Trading\Domain\Order\Exception\SignalValidityNotEndedException;
use TradeManeuver\Trading\Domain\Order\ValueObject\BrokerOrderId;
use TradeManeuver\Trading\Domain\Order\ValueObject\ClientOrderId;
use TradeManeuver\Trading\Domain\Order\ValueObject\ExecutedQuantity;
use TradeManeuver\Trading\Domain\Order\ValueObject\LimitPrice;
use TradeManeuver\Trading\Domain\Order\ValueObject\OrderId;
use TradeManeuver\Trading\Domain\Order\ValueObject\OrderQuantity;
use TradeManeuver\Trading\Domain\Order\ValueObject\OrderRejection;
use TradeManeuver\Trading\Domain\Order\ValueObject\OrderStatusAtBroker;
use TradeManeuver\Trading\Domain\Order\ValueObject\OrderSubmission;
use TradeManeuver\Trading\Domain\TradeSignal\ValueObject\Instrument;
use TradeManeuver\Trading\Domain\TradeSignal\ValueObject\TradeSignalId;

/**
 * A simulated order that Trade Maneuver creates for one trade signal under an investment configuration. It keeps a
 * snapshot of the order settings it used, so a later change to the investment configuration does not change it.
 */
final class Order
{
    private function __construct(
        private readonly OrderId $id,
        private readonly TradeSignalId $tradeSignalId,
        private readonly InvestmentConfigurationId $investmentConfigurationId,
        private OrderStatus $status,
        private ?BrokerOrderId $brokerOrderId,
        private ExecutionProgress $executionProgress,
        private ExecutedQuantity $executedQuantity,
        private ?CancellationReason $cancellationReason,
        private readonly OrderDirection $direction,
        private readonly Instrument $instrument,
        private LimitPrice $limitPrice,
        private OrderQuantity $quantity,
        private readonly OrderSettings $settings,
        private readonly DateTimeImmutable $createdAt,
        private ?DateTimeImmutable $submissionStartedAt,
        private ?DateTimeImmutable $endedAt,
        private readonly int $version,
    ) {}

    /**
     * Creates a buy order that awaits the operator's approval, with no execution progress yet. Its order quantity is
     * the largest whole number of units that the order amount of the settings buys at the limit price. It records
     * `OrderCreated`, or nothing when there is no order.
     *
     * @return self|null the order, or null when the order amount buys no unit at the limit price
     *
     * @throws InvalidOrderValueException when the limit price is not in the currency of the order amount
     */
    public static function createAwaitingApproval(
        OrderId $id,
        TradeSignalId $tradeSignalId,
        InvestmentConfigurationId $investmentConfigurationId,
        Instrument $instrument,
        LimitPrice $limitPrice,
        OrderSettings $settings,
        DateTimeImmutable $createdAt,
        DomainEventRecorderInterface $recorder,
    ): ?self {
        $units = $limitPrice->unitsAffordableWith($settings->orderAmount);
        if ($units === 0) {
            return null;
        }
        $quantity = OrderQuantity::of($units);
        $order = new self(
            $id,
            $tradeSignalId,
            $investmentConfigurationId,
            OrderStatus::AwaitingApproval,
            null,
            ExecutionProgress::None,
            ExecutedQuantity::none(),
            null,
            OrderDirection::Buy,
            $instrument,
            $limitPrice,
            $quantity,
            $settings,
            $createdAt,
            null,
            null,
            1,
        );
        $recorder->record(new OrderCreated(
            $id,
            $tradeSignalId,
            $investmentConfigurationId,
            OrderStatus::AwaitingApproval,
            OrderDirection::Buy,
            $instrument,
            $limitPrice,
            $quantity,
            $settings,
            $createdAt,
        ));

        return $order;
    }

    /**
     * Rebuilds a stored order without recording domain events. Only a terminal status has an end time, only an order
     * the broker accepted and did not reject has a broker order identity, only an open, cancelling, or expired order
     * has partial execution progress, and only a filled order has complete execution progress. The execution progress
     * matches the executed quantity. Only an order that has been cancelling has a cancellation reason: a cancelling or
     * expired order always has one, an order filled while cancelling keeps it, and an order the broker cancelled on its
     * own has none. Only an order whose submission
     * started has a submission start time: every order the broker answered for has one, and a lapsed order has one if
     * it lapsed while submitting.
     *
     * @throws InvalidOrderStateException when the stored state is one the order's behavior never produces
     */
    public static function fromStoredState(OrderId $id, OrderStateDto $state): self
    {
        // A status without an arm in this match fails PHPStan, so a new status states what it has.
        [$hasEndTime, $hasBrokerOrderId, $executionProgresses, $cancellationReasonRule, $submissionStartRule] = match ($state->status) {
            OrderStatus::AwaitingApproval, OrderStatus::Approved => [false, false, [ExecutionProgress::None], false, false],
            OrderStatus::Submitting => [false, false, [ExecutionProgress::None], false, true],
            OrderStatus::Open => [false, true, [ExecutionProgress::None, ExecutionProgress::Partial], false, true],
            OrderStatus::Cancelling => [false, true, [ExecutionProgress::None, ExecutionProgress::Partial], true, true],
            OrderStatus::Filled => [true, true, [ExecutionProgress::Complete], null, true],
            OrderStatus::Expired => [true, true, [ExecutionProgress::None, ExecutionProgress::Partial], true, true],
            OrderStatus::RefusedByOperator => [true, false, [ExecutionProgress::None], false, false],
            OrderStatus::Rejected => [true, false, [ExecutionProgress::None], false, true],
            OrderStatus::Lapsed => [true, false, [ExecutionProgress::None], false, null],
            OrderStatus::Cancelled => [true, true, [ExecutionProgress::None, ExecutionProgress::Partial], false, true],
        };
        self::ensureStored($hasEndTime === ($state->endedAt !== null), $id, sprintf(
            'is %s, so it %s have an end time.',
            $state->status->value,
            self::mustOrMustNot($hasEndTime),
        ));
        self::ensureStored($hasBrokerOrderId === ($state->brokerOrderId !== null), $id, sprintf(
            'is %s, so it %s have a broker order identity.',
            $state->status->value,
            self::mustOrMustNot($hasBrokerOrderId),
        ));
        self::ensureStored(in_array($state->executionProgress, $executionProgresses, true), $id, sprintf(
            'is %s, so its execution progress must be %s.',
            $state->status->value,
            implode(' or ', array_column($executionProgresses, 'value')),
        ));
        // A filled order may have a cancellation reason or not, so its rule is null.
        self::ensureStored($cancellationReasonRule === null || $cancellationReasonRule === ($state->cancellationReason !== null), $id, sprintf(
            'is %s, so it %s have a cancellation reason.',
            $state->status->value,
            self::mustOrMustNot($cancellationReasonRule === true),
        ));
        // A lapsed order may have lapsed before or during its submission, so its rule is null.
        self::ensureStored($submissionStartRule === null || $submissionStartRule === ($state->submissionStartedAt !== null), $id, sprintf(
            'is %s, so it %s have a submission start time.',
            $state->status->value,
            self::mustOrMustNot($submissionStartRule === true),
        ));
        $executedUnits = $state->executedQuantity->units();
        self::ensureStored($executedUnits <= $state->quantity->units(), $id, sprintf(
            'has the executed quantity %d, which exceeds its quantity %d.',
            $executedUnits,
            $state->quantity->units(),
        ));
        self::ensureStored(ExecutionProgress::of($executedUnits, $state->quantity->units()) === $state->executionProgress, $id, sprintf(
            'has the execution progress %s, which does not match the executed quantity %d of %d.',
            $state->executionProgress->value,
            $executedUnits,
            $state->quantity->units(),
        ));

        return new self(
            $id,
            $state->tradeSignalId,
            $state->investmentConfigurationId,
            $state->status,
            $state->brokerOrderId,
            $state->executionProgress,
            $state->executedQuantity,
            $state->cancellationReason,
            $state->direction,
            $state->instrument,
            $state->limitPrice,
            $state->quantity,
            $state->settings,
            $state->createdAt,
            $state->submissionStartedAt,
            $state->endedAt,
            $state->version,
        );
    }

    public function id(): OrderId
    {
        return $this->id;
    }

    public function tradeSignalId(): TradeSignalId
    {
        return $this->tradeSignalId;
    }

    public function status(): OrderStatus
    {
        return $this->status;
    }

    public function limitPrice(): LimitPrice
    {
        return $this->limitPrice;
    }

    /**
     * The executed quantity that an order's ending reports with its signal outcome.
     */
    public function executedQuantity(): ExecutedQuantity
    {
        return $this->executedQuantity;
    }

    public function state(): OrderStateDto
    {
        return new OrderStateDto(
            $this->tradeSignalId,
            $this->investmentConfigurationId,
            $this->status,
            $this->brokerOrderId,
            $this->executionProgress,
            $this->executedQuantity,
            $this->cancellationReason,
            $this->direction,
            $this->instrument,
            $this->limitPrice,
            $this->quantity,
            $this->settings,
            $this->createdAt,
            $this->submissionStartedAt,
            $this->endedAt,
            $this->version,
        );
    }

    /**
     * Approves an order awaiting approval, optionally at a new limit price chosen by the operator. A new limit price
     * recalculates the quantity from the order amount of the snapshot; one at which the order amount buys no unit is
     * refused, and the order stays awaiting approval. Once signal validity has ended, the order can no longer be
     * approved; its lapse is a separate transition. The approval records `OrderApproved`.
     *
     * @throws OrderNotAwaitingApprovalException
     * @throws SignalValidityEndedException
     * @throws InvalidOrderValueException when the new limit price is in another currency
     * @throws ApprovalLeavesZeroQuantityException
     */
    public function approve(
        ?LimitPrice $newLimitPrice,
        DateTimeImmutable $validUntil,
        DateTimeImmutable $approvedAt,
        DomainEventRecorderInterface $recorder,
    ): void {
        $this->ensureAwaitingApproval();
        if ($approvedAt >= $validUntil) {
            throw new SignalValidityEndedException(sprintf(
                'The signal validity of the order "%s" ended at %s, so it can no longer be approved.',
                $this->id->toString(),
                $validUntil->format(DATE_ATOM),
            ));
        }
        $previousLimitPrice = $this->limitPrice;
        $previousQuantity = $this->quantity;
        if ($newLimitPrice !== null) {
            $this->quantity = $this->quantityAt($newLimitPrice);
            $this->limitPrice = $newLimitPrice;
        }
        $this->status = OrderStatus::Approved;
        $recorder->record(new OrderApproved(
            $this->id,
            $this->tradeSignalId,
            $previousLimitPrice,
            $this->limitPrice,
            $previousQuantity,
            $this->quantity,
            $approvedAt,
        ));
    }

    /**
     * Refuses an order awaiting approval, which ends it, and records `OrderRefused`.
     *
     * @throws OrderNotAwaitingApprovalException
     */
    public function refuse(DateTimeImmutable $refusedAt, DomainEventRecorderInterface $recorder): void
    {
        $this->ensureAwaitingApproval();
        $this->status = OrderStatus::RefusedByOperator;
        $this->endedAt = $refusedAt;
        $recorder->record(new OrderRefused($this->id, $this->tradeSignalId, $this->limitPrice, $this->quantity, $refusedAt));
    }

    /**
     * Records the intent to submit an approved order to the broker: the order is submitting until the broker's
     * acceptance is recorded. It records `OrderSubmissionStarted` and returns what the broker receives.
     *
     * @throws InvalidOrderTransitionException when the order is not approved
     */
    public function startSubmission(DateTimeImmutable $startedAt, DomainEventRecorderInterface $recorder): OrderSubmission
    {
        if ($this->status !== OrderStatus::Approved) {
            throw new InvalidOrderTransitionException(sprintf(
                'Only an approved order can be submitted, and the order "%s" is %s.',
                $this->id->toString(),
                $this->status->value,
            ));
        }
        $this->status = OrderStatus::Submitting;
        $this->submissionStartedAt = $startedAt;
        $clientOrderId = ClientOrderId::of($this->id);
        $recorder->record(new OrderSubmissionStarted($this->id, $this->tradeSignalId, $clientOrderId, $startedAt));

        return new OrderSubmission(
            $clientOrderId,
            $this->settings->brokerageAccount,
            $this->instrument,
            $this->direction,
            $this->quantity,
            $this->limitPrice,
        );
    }

    /**
     * Records the broker's acceptance of a submitting order, which is then open at the broker under the broker order
     * identity, and records `OrderAccepted`.
     *
     * @throws InvalidOrderTransitionException when the order is not submitting
     */
    public function accept(BrokerOrderId $brokerOrderId, DateTimeImmutable $acceptedAt, DomainEventRecorderInterface $recorder): void
    {
        if ($this->status !== OrderStatus::Submitting) {
            throw new InvalidOrderTransitionException(sprintf(
                'Only a submitting order can be accepted by the broker, and the order "%s" is %s.',
                $this->id->toString(),
                $this->status->value,
            ));
        }
        $this->status = OrderStatus::Open;
        $this->brokerOrderId = $brokerOrderId;
        $recorder->record(new OrderAccepted($this->id, $this->tradeSignalId, ClientOrderId::of($this->id), $brokerOrderId, $acceptedAt));
    }

    /**
     * Records the broker's refusal to accept a submitting order, which ends the order as rejected with no broker order
     * identity, and records `OrderRejected`.
     *
     * @throws InvalidOrderTransitionException when the order is not submitting
     */
    public function reject(OrderRejection $rejection, DateTimeImmutable $rejectedAt, DomainEventRecorderInterface $recorder): void
    {
        if ($this->status !== OrderStatus::Submitting) {
            throw new InvalidOrderTransitionException(sprintf(
                'Only a submitting order can be rejected by the broker, and the order "%s" is %s.',
                $this->id->toString(),
                $this->status->value,
            ));
        }
        $this->status = OrderStatus::Rejected;
        $this->endedAt = $rejectedAt;
        $recorder->record(new OrderRejected($this->id, $this->tradeSignalId, ClientOrderId::of($this->id), $rejection, $rejectedAt));
    }

    /**
     * Records the executed quantity that the broker reports for an open or cancelling order after a fill, counted from
     * the start of its execution. A report of no more than the executed quantity already recorded, such as a fill
     * reported again or reported after a later one, changes nothing. A fill of part of the quantity makes the execution
     * progress partial, keeps the order's status, and records `OrderPartlyFilled`. A fill of the entire quantity
     * completes the execution progress, ends the order as filled, also while it is cancelling, and records
     * `OrderFilled`.
     *
     * @return bool whether the report changed the order
     *
     * @throws InvalidOrderValueException when the executed quantity exceeds the order quantity
     * @throws InvalidOrderTransitionException when the order is neither open nor cancelling
     */
    public function recordFill(ExecutedQuantity $executedQuantity, DateTimeImmutable $filledAt, DomainEventRecorderInterface $recorder): bool
    {
        $this->ensureWithinQuantity($executedQuantity);
        $units = $executedQuantity->units();
        if ($units <= $this->executedQuantity->units()) {
            return false;
        }
        // Only an order the broker accepted has a broker order identity.
        $brokerOrderId = $this->brokerOrderId;
        if (($this->status !== OrderStatus::Open && $this->status !== OrderStatus::Cancelling) || $brokerOrderId === null) {
            throw new InvalidOrderTransitionException(sprintf(
                'Only an open or cancelling order can be filled, and the order "%s" is %s.',
                $this->id->toString(),
                $this->status->value,
            ));
        }
        $this->executedQuantity = $executedQuantity;
        $this->executionProgress = ExecutionProgress::of($units, $this->quantity->units());
        if ($this->executionProgress === ExecutionProgress::Partial) {
            $recorder->record(new OrderPartlyFilled(
                $this->id,
                $this->tradeSignalId,
                ClientOrderId::of($this->id),
                $brokerOrderId,
                $executedQuantity,
                $filledAt,
            ));

            return true;
        }
        $this->endAsFilled($brokerOrderId, $filledAt, $recorder);

        return true;
    }

    /**
     * The time event "signal validity ends" for the order. An order awaiting approval or approved was never submitted,
     * so it lapses, a terminal status, and records `OrderLapsed`. An open order is cancelling, with the cancellation
     * reason "end of signal validity", until the broker confirms the cancellation of its remainder, and records
     * `OrderCancellationStarted`. An order that is submitting, already cancelling, or has ended changes nothing.
     *
     * @return bool whether it changed the order
     *
     * @throws SignalValidityNotEndedException when the signal validity has not ended at the time given
     */
    public function endSignalValidity(DateTimeImmutable $validUntil, DateTimeImmutable $at, DomainEventRecorderInterface $recorder): bool
    {
        if ($at < $validUntil) {
            throw new SignalValidityNotEndedException(sprintf(
                'The signal validity of the order "%s" ends at %s, so it has not ended at %s.',
                $this->id->toString(),
                $validUntil->format(DATE_ATOM),
                $at->format(DATE_ATOM),
            ));
        }
        $previousStatus = $this->status;
        if (in_array($previousStatus, [OrderStatus::AwaitingApproval, OrderStatus::Approved], true)) {
            $this->lapse(null, $at, $recorder);

            return true;
        }
        // Only an order the broker accepted has a broker order identity.
        $brokerOrderId = $this->brokerOrderId;
        if ($previousStatus !== OrderStatus::Open || $brokerOrderId === null) {
            return false;
        }
        $this->status = OrderStatus::Cancelling;
        $this->cancellationReason = CancellationReason::EndOfSignalValidity;
        $recorder->record(new OrderCancellationStarted(
            $this->id,
            $this->tradeSignalId,
            ClientOrderId::of($this->id),
            $brokerOrderId,
            CancellationReason::EndOfSignalValidity,
            $at,
        ));

        return true;
    }

    /**
     * The client order identity under which the broker is asked to cancel the order while it is cancelling, also again
     * when an earlier request failed; null for an order in any other status.
     */
    public function cancellationToRequest(): ?ClientOrderId
    {
        return $this->status === OrderStatus::Cancelling ? ClientOrderId::of($this->id) : null;
    }

    /**
     * Records the broker's confirmation that it cancelled the remainder of a cancelling order, with the quantity the
     * broker executed for the order in all, which ends the order as expired and records `OrderExpired`. The executed
     * quantity is the larger of the one confirmed and the one already recorded, so a fill reported before the
     * confirmation is never lost. When the broker executed the entire quantity, the order ends as filled instead and
     * records `OrderFilled`. A confirmation repeated after the order ended changes nothing.
     *
     * @return bool whether the confirmation changed the order
     *
     * @throws InvalidOrderValueException when the executed quantity exceeds the order quantity
     * @throws InvalidOrderTransitionException when the order is not cancelling and did not end after cancelling
     */
    public function confirmCancellation(ExecutedQuantity $executedQuantity, DateTimeImmutable $cancelledAt, DomainEventRecorderInterface $recorder): bool
    {
        if ($this->cancellationReason !== null && $this->hasEnded()) {
            return false;
        }
        $brokerOrderId = $this->brokerOrderId;
        if ($this->status !== OrderStatus::Cancelling || $brokerOrderId === null) {
            throw new InvalidOrderTransitionException(sprintf(
                'Only a cancelling order can have its cancellation confirmed, and the order "%s" is %s.',
                $this->id->toString(),
                $this->status->value,
            ));
        }
        $this->ensureWithinQuantity($executedQuantity);
        $units = max($executedQuantity->units(), $this->executedQuantity->units());
        $this->executedQuantity = ExecutedQuantity::of($units);
        $this->executionProgress = ExecutionProgress::of($units, $this->quantity->units());
        if ($this->executionProgress === ExecutionProgress::Complete) {
            $this->endAsFilled($brokerOrderId, $cancelledAt, $recorder);

            return true;
        }
        $this->status = OrderStatus::Expired;
        $this->endedAt = $cancelledAt;
        $recorder->record(new OrderExpired(
            $this->id,
            $this->tradeSignalId,
            ClientOrderId::of($this->id),
            $brokerOrderId,
            $this->executedQuantity,
            $cancelledAt,
        ));

        return true;
    }

    /**
     * Records the broker's answer to a status query for a submitting order, whose submission outcome is uncertain. An
     * order the broker holds open becomes open under the broker order identity and records `OrderAccepted`; when the
     * broker executed part of its quantity, the execution progress is partial and it also records `OrderPartlyFilled`.
     * An order the broker filled completely ends as filled and records `OrderAccepted` and `OrderFilled`. An order the
     * broker cancelled ends as cancelled with the quantity the broker executed, and records `OrderAccepted` and
     * `OrderCancelled`. An order the broker rejected ends as rejected and records `OrderRejected`. An order the broker
     * does not know stays submitting while its signal validity lasts; once it has ended, the order lapses and records
     * `OrderLapsed`. Only that explicit answer lapses a submitting order. An answer for an order that is no longer
     * submitting, such as one another query already resolved, changes nothing.
     *
     * @return bool whether the answer changed the order
     *
     * @throws InvalidOrderValueException when the executed quantity contradicts the answer or the order quantity
     */
    public function resolveSubmission(OrderStatusAtBroker $statusAtBroker, DateTimeImmutable $validUntil, DateTimeImmutable $at, DomainEventRecorderInterface $recorder): bool
    {
        if ($this->status !== OrderStatus::Submitting) {
            return false;
        }

        return match ($statusAtBroker->status()) {
            StatusAtBroker::Unknown => $this->lapseOnceSignalValidityEnded($validUntil, $at, $recorder),
            StatusAtBroker::Rejected => $this->rejectAsAnswered($statusAtBroker->rejection(), $at, $recorder),
            StatusAtBroker::Open, StatusAtBroker::Filled, StatusAtBroker::Cancelled => $this->acceptAsAnswered($statusAtBroker, $at, $recorder),
        };
    }

    /**
     * Whether the order reached a terminal status.
     */
    public function hasEnded(): bool
    {
        return $this->endedAt !== null;
    }

    private static function mustOrMustNot(bool $must): string
    {
        return $must ? 'must' : 'must not';
    }

    /**
     * @throws InvalidOrderStateException
     */
    private static function ensureStored(bool $consistent, OrderId $id, string $inconsistency): void
    {
        if (! $consistent) {
            throw new InvalidOrderStateException(sprintf('The stored order "%s" %s', $id->toString(), $inconsistency));
        }
    }

    /**
     * Ends the order as lapsed and records `OrderLapsed` with the status it had, and with its client order identity if
     * it lapsed while submitting.
     */
    private function lapse(?ClientOrderId $clientOrderId, DateTimeImmutable $lapsedAt, DomainEventRecorderInterface $recorder): void
    {
        $previousStatus = $this->status;
        $this->status = OrderStatus::Lapsed;
        $this->endedAt = $lapsedAt;
        $recorder->record(new OrderLapsed($this->id, $this->tradeSignalId, $previousStatus, $lapsedAt, $clientOrderId));
    }

    /**
     * A submitting order that the broker does not know lapses only once its signal validity has ended.
     */
    private function lapseOnceSignalValidityEnded(DateTimeImmutable $validUntil, DateTimeImmutable $at, DomainEventRecorderInterface $recorder): bool
    {
        if ($at < $validUntil) {
            return false;
        }
        $this->lapse(ClientOrderId::of($this->id), $at, $recorder);

        return true;
    }

    private function rejectAsAnswered(OrderRejection $rejection, DateTimeImmutable $rejectedAt, DomainEventRecorderInterface $recorder): bool
    {
        $this->reject($rejection, $rejectedAt, $recorder);

        return true;
    }

    /**
     * Records the acceptance of an order that the broker holds or held, then what the broker did with it.
     *
     * @throws InvalidOrderValueException when the executed quantity contradicts the answer or the order quantity
     */
    private function acceptAsAnswered(OrderStatusAtBroker $statusAtBroker, DateTimeImmutable $at, DomainEventRecorderInterface $recorder): bool
    {
        $executedQuantity = $statusAtBroker->executedQuantity();
        $this->ensureWithinQuantity($executedQuantity);
        $this->ensureAnswerMatchesQuantity($statusAtBroker->status(), $executedQuantity);
        $brokerOrderId = $statusAtBroker->brokerOrderId();
        $this->accept($brokerOrderId, $at, $recorder);
        if ($statusAtBroker->status() !== StatusAtBroker::Cancelled) {
            $this->recordFill($executedQuantity, $at, $recorder);

            return true;
        }
        $this->executedQuantity = $executedQuantity;
        $this->executionProgress = ExecutionProgress::of($executedQuantity->units(), $this->quantity->units());
        $this->status = OrderStatus::Cancelled;
        $this->endedAt = $at;
        $recorder->record(new OrderCancelled($this->id, $this->tradeSignalId, ClientOrderId::of($this->id), $brokerOrderId, $executedQuantity, $at));

        return true;
    }

    /**
     * A filled order has its entire quantity executed, and an open or cancelled one has part of it left.
     *
     * @throws InvalidOrderValueException
     */
    private function ensureAnswerMatchesQuantity(StatusAtBroker $status, ExecutedQuantity $executedQuantity): void
    {
        $executedUnits = $executedQuantity->units();
        $units = $this->quantity->units();
        $inconsistency = match (true) {
            $status === StatusAtBroker::Filled && $executedUnits !== $units => 'filled with the executed quantity %2$d, which is not its quantity %3$d.',
            $status === StatusAtBroker::Open && $executedUnits === $units => 'open with the executed quantity %2$d, which leaves nothing of its quantity %3$d open.',
            $status === StatusAtBroker::Cancelled && $executedUnits === $units => 'cancelled with the executed quantity %2$d, which leaves nothing of its quantity %3$d to cancel.',
            default => null,
        };
        if ($inconsistency !== null) {
            throw new InvalidOrderValueException(sprintf('The broker reports the order "%1$s" '.$inconsistency, $this->id->toString(), $executedUnits, $units));
        }
    }

    /**
     * Ends an order whose entire quantity the broker executed as filled, and records `OrderFilled`.
     */
    private function endAsFilled(BrokerOrderId $brokerOrderId, DateTimeImmutable $filledAt, DomainEventRecorderInterface $recorder): void
    {
        $this->status = OrderStatus::Filled;
        $this->endedAt = $filledAt;
        $recorder->record(new OrderFilled(
            $this->id,
            $this->tradeSignalId,
            ClientOrderId::of($this->id),
            $brokerOrderId,
            $this->executedQuantity,
            $filledAt,
        ));
    }

    /**
     * @throws InvalidOrderValueException when the executed quantity exceeds the order quantity
     */
    private function ensureWithinQuantity(ExecutedQuantity $executedQuantity): void
    {
        if ($executedQuantity->units() > $this->quantity->units()) {
            throw new InvalidOrderValueException(sprintf(
                'The executed quantity %d exceeds the quantity %d of the order "%s".',
                $executedQuantity->units(),
                $this->quantity->units(),
                $this->id->toString(),
            ));
        }
    }

    /**
     * @throws OrderNotAwaitingApprovalException
     */
    private function ensureAwaitingApproval(): void
    {
        if ($this->status !== OrderStatus::AwaitingApproval) {
            throw new OrderNotAwaitingApprovalException(sprintf(
                'Only an order awaiting approval can be approved or refused, and the order "%s" is %s.',
                $this->id->toString(),
                $this->status->value,
            ));
        }
    }

    /**
     * @throws InvalidOrderValueException when the limit price is not in the currency of the order amount
     * @throws ApprovalLeavesZeroQuantityException
     */
    private function quantityAt(LimitPrice $limitPrice): OrderQuantity
    {
        $units = $limitPrice->unitsAffordableWith($this->settings->orderAmount);
        if ($units === 0) {
            throw new ApprovalLeavesZeroQuantityException(sprintf(
                'The order amount %s %s buys no unit at the limit price %s %s.',
                $this->settings->orderAmount->amount(),
                $limitPrice->currencyCode(),
                $limitPrice->amount(),
                $limitPrice->currencyCode(),
            ));
        }

        return OrderQuantity::of($units);
    }
}
