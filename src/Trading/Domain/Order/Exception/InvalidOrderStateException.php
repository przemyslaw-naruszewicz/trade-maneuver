<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Domain\Order\Exception;

/**
 * A stored order in a state that the order's own behavior never produces.
 */
final class InvalidOrderStateException extends OrderException {}
