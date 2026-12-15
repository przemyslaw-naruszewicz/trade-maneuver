<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Domain\Order;

use TradeManeuver\Trading\Domain\Order\Dto\OrderStateDto;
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
