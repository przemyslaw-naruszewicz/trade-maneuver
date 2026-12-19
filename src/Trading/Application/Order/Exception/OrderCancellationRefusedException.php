<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Application\Order\Exception;

use RuntimeException;
use Throwable;
use TradeManeuver\Trading\Domain\Order\ValueObject\OrderId;

/**
 * The operator's cancellation of an order whose status does not allow it, or no longer allowed it once the
 * cancellation was to be saved. Nothing changed.
 */
final class OrderCancellationRefusedException extends RuntimeException
{
    public static function forOrder(OrderId $id, Throwable $previous): self
    {
        return new self(sprintf('The order "%s" cannot be cancelled in its current status, so nothing changed.', $id->toString()), previous: $previous);
    }
}
