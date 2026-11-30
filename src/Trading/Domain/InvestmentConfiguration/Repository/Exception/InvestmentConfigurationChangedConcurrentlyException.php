<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Domain\InvestmentConfiguration\Repository\Exception;

use RuntimeException;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\ValueObject\InvestmentConfigurationId;

/**
 * Another edit saved the investment configuration after the version that an edit is based on, so nothing was saved.
 */
final class InvestmentConfigurationChangedConcurrentlyException extends RuntimeException
{
    public static function withId(InvestmentConfigurationId $id, int $version): self
    {
        return new self(sprintf('The investment configuration "%s" changed after its version %d.', $id->toString(), $version));
    }
}
