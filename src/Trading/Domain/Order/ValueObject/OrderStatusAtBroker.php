<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Domain\Order\ValueObject;

use TradeManeuver\Trading\Domain\Order\Enum\StatusAtBroker;
use TradeManeuver\Trading\Domain\Order\Exception\InvalidOrderValueException;

/**
 * The broker's answer to a status query for an order by its client order identity. An order the broker accepted has
 * the broker order identity and the quantity the broker executed for it, a rejected order has the order rejection, and
 * an order the broker does not know has neither.
 */
final readonly class OrderStatusAtBroker
{
    private function __construct(
        private StatusAtBroker $status,
        private ?BrokerOrderId $brokerOrderId,
        private ExecutedQuantity $executedQuantity,
        private ?OrderRejection $rejection,
    ) {}

    public static function open(BrokerOrderId $brokerOrderId, ExecutedQuantity $executedQuantity): self
    {
        return new self(StatusAtBroker::Open, $brokerOrderId, $executedQuantity, null);
    }

    public static function filled(BrokerOrderId $brokerOrderId, ExecutedQuantity $executedQuantity): self
    {
        return new self(StatusAtBroker::Filled, $brokerOrderId, $executedQuantity, null);
    }

    public static function cancelled(BrokerOrderId $brokerOrderId, ExecutedQuantity $executedQuantity): self
    {
        return new self(StatusAtBroker::Cancelled, $brokerOrderId, $executedQuantity, null);
    }

    public static function rejected(OrderRejection $rejection): self
    {
        return new self(StatusAtBroker::Rejected, null, ExecutedQuantity::none(), $rejection);
    }

    public static function unknown(): self
    {
        return new self(StatusAtBroker::Unknown, null, ExecutedQuantity::none(), null);
    }

    public function status(): StatusAtBroker
    {
        return $this->status;
    }

    /**
     * @throws InvalidOrderValueException when the broker did not accept the order, so it gave it no identity
     */
    public function brokerOrderId(): BrokerOrderId
    {
        return $this->brokerOrderId ?? throw new InvalidOrderValueException(sprintf(
            'The broker gives an order that is %s at the broker no broker order identity.',
            $this->status->value,
        ));
    }

    /**
     * The quantity the broker executed for the order in all; zero for an order it rejected or does not know.
     */
    public function executedQuantity(): ExecutedQuantity
    {
        return $this->executedQuantity;
    }

    /**
     * @throws InvalidOrderValueException when the broker did not reject the order
     */
    public function rejection(): OrderRejection
    {
        return $this->rejection ?? throw new InvalidOrderValueException(sprintf(
            'An order that is %s at the broker has no order rejection.',
            $this->status->value,
        ));
    }

    /**
     * A filled order has its entire quantity executed, and an open or cancelled one has part of it left.
     *
     * @throws InvalidOrderValueException when the executed quantity contradicts the answer
     */
    public function ensureMatchesQuantity(OrderId $orderId, OrderQuantity $quantity): void
    {
        $id = $orderId->toString();
        $executedUnits = $this->executedQuantity->units();
        $units = $quantity->units();
        $contradiction = match (true) {
            $this->status === StatusAtBroker::Filled && $executedUnits !== $units => sprintf(
                'The broker reports the order "%s" filled with the executed quantity %d, which is not its quantity %d.',
                $id,
                $executedUnits,
                $units,
            ),
            $this->status === StatusAtBroker::Open && $executedUnits === $units => sprintf(
                'The broker reports the order "%s" open with the executed quantity %d, which leaves nothing of its quantity %d open.',
                $id,
                $executedUnits,
                $units,
            ),
            $this->status === StatusAtBroker::Cancelled && $executedUnits === $units => sprintf(
                'The broker reports the order "%s" cancelled with the executed quantity %d, which leaves nothing of its quantity %d to cancel.',
                $id,
                $executedUnits,
                $units,
            ),
            default => null,
        };
        if ($contradiction !== null) {
            throw new InvalidOrderValueException($contradiction);
        }
    }
}
