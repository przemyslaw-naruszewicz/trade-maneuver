<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Domain\Operator\Exception;

/**
 * A stored operator account in a state that the operator's own behavior never produces.
 */
final class InvalidOperatorStateException extends OperatorException {}
