<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Domain\Order\ValueObject;

use TradeManeuver\Trading\Domain\Order\Exception\InvalidOrderValueException;

/**
 * The broker's refusal to accept a submitted order, with the reason the broker gives, written for people. Trade
 * Maneuver handles every reason the same way, a limit price that does not match the instrument's tick size included.
 */
final readonly class OrderRejection
{
    /**
     * @throws InvalidOrderValueException
     */
    public function __construct(private string $reason)
    {
        if (trim($reason) === '') {
            throw new InvalidOrderValueException('The reason of an order rejection must not be empty.');
        }
    }

    public function reason(): string
    {
        return $this->reason;
    }
}
