<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Application\Order\Query;

use TradeManeuver\Trading\Application\Order\Query\Dto\OrderDto;
use TradeManeuver\Trading\Domain\Order\Repository\Exception\OrderDoesNotExistException;
use TradeManeuver\Trading\Domain\Order\ValueObject\OrderId;

/**
 * Reads orders for the submission workflow without loading the aggregate. What it returns may be stale, so a command
 * still decides on the order itself.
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
}
