<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Domain\Order\Exception;

/**
 * The end of signal validity was applied to an order whose signal validity has not ended. Nothing changed.
 */
final class SignalValidityNotEndedException extends OrderException {}
