<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Domain\Order\ValueObject;

use TradeManeuver\Trading\Domain\Order\Exception\InvalidOrderValueException;

/**
 * The whole number of an order's units that the broker has executed, from zero up.
 */
final readonly class ExecutedQuantity
{
    private function __construct(private int $units) {}

    public static function none(): self
    {
        return new self(0);
    }

    /**
     * @throws InvalidOrderValueException
     */
    public static function of(int $units): self
    {
        if ($units < 0) {
            throw new InvalidOrderValueException(sprintf('The executed quantity must not be negative, not %d.', $units));
        }

        return new self($units);
    }

    public function units(): int
    {
        return $this->units;
    }
}
