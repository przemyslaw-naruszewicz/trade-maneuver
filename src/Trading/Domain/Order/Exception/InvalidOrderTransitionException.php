<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Domain\Order\Exception;

/**
 * A step of submission or execution that the order's status does not allow. Nothing changed.
 */
final class InvalidOrderTransitionException extends OrderException {}
