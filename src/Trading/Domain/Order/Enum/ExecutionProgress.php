<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Domain\Order\Enum;

/**
 * How much of an order's quantity the broker has executed, tracked together with the executed quantity: none, partial
 * while part of the quantity stays unexecuted, or complete when the broker executed the entire quantity.
 */
enum ExecutionProgress: string
{
    case None = 'none';
    case Partial = 'partial';
    case Complete = 'complete';

    /**
     * The execution progress of an order of the quantity with the executed quantity, both in whole units.
     */
    public static function of(int $executedUnits, int $quantityUnits): self
    {
        return match (true) {
            $executedUnits === 0 => self::None,
            $executedUnits < $quantityUnits => self::Partial,
            default => self::Complete,
        };
    }
}
