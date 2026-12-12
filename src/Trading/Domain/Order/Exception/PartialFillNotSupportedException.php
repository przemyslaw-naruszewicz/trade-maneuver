<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Domain\Order\Exception;

/**
 * A fill that leaves part of an order's quantity unexecuted, which Trade Maneuver does not process yet. Nothing
 * changed.
 */
final class PartialFillNotSupportedException extends OrderException {}
