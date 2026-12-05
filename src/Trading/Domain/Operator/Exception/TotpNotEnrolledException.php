<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Domain\Operator\Exception;

final class TotpNotEnrolledException extends OperatorException
{
    public static function create(): self
    {
        return new self('A TOTP code is accepted only after TOTP enrolment.');
    }
}
