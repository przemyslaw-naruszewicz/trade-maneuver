<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Domain\Order\ValueObject;

use TradeManeuver\Trading\Domain\Order\Exception\InvalidOrderValueException;

/**
 * The identity that the broker gives an order it accepted.
 */
final readonly class BrokerOrderId
{
    /**
     * @throws InvalidOrderValueException
     */
    public function __construct(private string $value)
    {
        if (trim($value) === '') {
            throw new InvalidOrderValueException('The broker order identity must not be empty.');
        }
    }

    public function toString(): string
    {
        return $this->value;
    }
}
