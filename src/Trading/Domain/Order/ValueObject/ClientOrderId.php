<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Domain\Order\ValueObject;

use TradeManeuver\Trading\Domain\Order\Exception\InvalidOrderValueException;

/**
 * The identity under which Trade Maneuver submits an order to the broker. It is derived from the order identity, so a
 * repeated submission of the same order carries the same one, and the order identity can be read back from it.
 */
final readonly class ClientOrderId
{
    private const string PREFIX = 'tm-';

    private function __construct(private OrderId $orderId) {}

    public static function of(OrderId $orderId): self
    {
        return new self($orderId);
    }

    /**
     * @throws InvalidOrderValueException when the value is not derived from an order identity
     */
    public static function fromString(string $value): self
    {
        if (! str_starts_with($value, self::PREFIX)) {
            throw new InvalidOrderValueException(sprintf('The client order identity "%s" is not derived from an order identity.', $value));
        }

        return new self(new OrderId(substr($value, strlen(self::PREFIX))));
    }

    public function orderId(): OrderId
    {
        return $this->orderId;
    }

    public function toString(): string
    {
        return self::PREFIX.$this->orderId->toString();
    }
}
