<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Application\Order\Query;

use DateTimeImmutable;
use TradeManeuver\Trading\Application\Order\Query\Dto\OrderDto;
use TradeManeuver\Trading\Domain\Order\Repository\Exception\OrderDoesNotExistException;
use TradeManeuver\Trading\Domain\Order\ValueObject\OrderId;

/**
 * Reads orders for the submission workflow, its resolution, and the time event "signal validity ends" without loading
 * the aggregate.
 * What it returns may be stale, so a command still decides on the order itself.
 */
interface OrderQueryInterface
{
    /**
     * @throws OrderDoesNotExistException
     */
    public function get(OrderId $id): OrderDto;

    /**
     * The approved orders, which wait for their submission to the broker, those whose signal validity ends soonest
     * first.
     *
     * @return list<OrderDto>
     */
    public function approved(): array;

    /**
     * The orders whose signal validity ended at the time and that the end of signal validity still changes or asks the
     * broker to cancel: those awaiting approval, approved, open, or cancelling. A submitting order is not among them,
     * because the broker's answer to its submission decides it first.
     *
     * @return list<OrderId>
     */
    public function withSignalValidityEndedAt(DateTimeImmutable $at): array;

    /**
     * The cancelling orders whose signal validity has not ended at the time, those the operator cancelled, whose
     * cancellation the broker has not confirmed yet.
     *
     * @return list<OrderId>
     */
    public function cancellingWithSignalValidityLastingAt(DateTimeImmutable $at): array;

    /**
     * The submitting orders whose submission started at or before the time, the earliest first.
     *
     * @return list<OrderDto>
     */
    public function submittingSince(DateTimeImmutable $startedBy): array;
}
