<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Domain\Order;

use TradeManeuver\Trading\Domain\Order\Dto\OrderStateDto;
use TradeManeuver\Trading\Domain\Order\Enum\CancellationReason;
use TradeManeuver\Trading\Domain\Order\Enum\ExecutionProgress;
use TradeManeuver\Trading\Domain\Order\Enum\OrderStatus;
use TradeManeuver\Trading\Domain\Order\Exception\InvalidOrderStateException;
use TradeManeuver\Trading\Domain\Order\ValueObject\OrderId;

/**
 * The rules a stored order meets, because the order's behavior produces no other state. The order checks them before
 * it rebuilds itself from stored state.
 */
final class StoredOrderStateRules
{
    /**
     * @throws InvalidOrderStateException when the stored state is one the order's behavior never produces
     */
    public static function ensureConsistent(OrderId $id, OrderStateDto $state): void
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
            // A cancelled order may have reached the broker or not, which ensureCancelledConsistently() checks.
            OrderStatus::Cancelled => [true, null, [ExecutionProgress::None, ExecutionProgress::Partial], null, null],
        };
        self::ensureStored($hasEndTime === ($state->endedAt !== null), $id, sprintf(
            'is %s, so it %s have an end time.',
            $state->status->value,
            self::mustOrMustNot($hasEndTime),
        ));
        self::ensureStored($hasBrokerOrderId === null || $hasBrokerOrderId === ($state->brokerOrderId !== null), $id, sprintf(
            'is %s, so it %s have a broker order identity.',
            $state->status->value,
            self::mustOrMustNot($hasBrokerOrderId === true),
        ));
        self::ensureStored(in_array($state->executionProgress, $executionProgresses, true), $id, sprintf(
            'is %s, so its execution progress must be %s.',
            $state->status->value,
            implode(' or ', array_column($executionProgresses, 'value')),
        ));
        // A filled or cancelled order may have a cancellation reason or not, so its rule is null.
        self::ensureStored($cancellationReasonRule === null || $cancellationReasonRule === ($state->cancellationReason !== null), $id, sprintf(
            'is %s, so it %s have a cancellation reason.',
            $state->status->value,
            self::mustOrMustNot($cancellationReasonRule === true),
        ));
        self::ensureCancellationReasonFitsTheEnding($id, $state);
        // A lapsed order may have lapsed before or during its submission, so its rule is null.
        self::ensureStored($submissionStartRule === null || $submissionStartRule === ($state->submissionStartedAt !== null), $id, sprintf(
            'is %s, so it %s have a submission start time.',
            $state->status->value,
            self::mustOrMustNot($submissionStartRule === true),
        ));
        if ($state->status === OrderStatus::Cancelled) {
            self::ensureCancelledConsistently($id, $state);
        }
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
    }

    /**
     * Only the end of signal validity makes an order expired, and only the operator or the broker cancels one.
     *
     * @throws InvalidOrderStateException
     */
    private static function ensureCancellationReasonFitsTheEnding(OrderId $id, OrderStateDto $state): void
    {
        $endOfSignalValidity = $state->cancellationReason === CancellationReason::EndOfSignalValidity;
        if ($state->status === OrderStatus::Expired) {
            self::ensureStored($endOfSignalValidity, $id, 'is expired, so its cancellation reason must be end_of_signal_validity.');
        }
        if ($state->status === OrderStatus::Cancelled) {
            self::ensureStored(! $endOfSignalValidity, $id, 'is cancelled, so its cancellation reason must not be end_of_signal_validity.');
        }
    }

    /**
     * A cancelled order reached the broker exactly when its submission started. One that did not, which the operator
     * cancelled while it was approved, has nothing executed and was never cancelling.
     *
     * @throws InvalidOrderStateException
     */
    private static function ensureCancelledConsistently(OrderId $id, OrderStateDto $state): void
    {
        $submitted = $state->submissionStartedAt !== null;
        self::ensureStored($submitted === ($state->brokerOrderId !== null), $id, sprintf(
            'is cancelled %s a submission start time, so it %s have a broker order identity.',
            $submitted ? 'with' : 'without',
            self::mustOrMustNot($submitted),
        ));
        if ($state->brokerOrderId !== null) {
            return;
        }
        self::ensureStored($state->executionProgress === ExecutionProgress::None, $id, 'is cancelled without a broker order identity, so its execution progress must be none.');
        self::ensureStored($state->cancellationReason === null, $id, 'is cancelled without a broker order identity, so it must not have a cancellation reason.');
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
}
