<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Application\InvestmentConfiguration\Exception;

use RuntimeException;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\Exception\InvalidLimitPriceToleranceException;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\Exception\InvalidOrderAmountException;

/**
 * An edit with an invalid order amount, an invalid limit price tolerance, or both, so that the operator sees every
 * invalid setting at once. Nothing changed.
 */
final class InvalidInvestmentConfigurationEditException extends RuntimeException
{
    public function __construct(
        public readonly ?InvalidOrderAmountException $orderAmount,
        public readonly ?InvalidLimitPriceToleranceException $limitPriceTolerance,
    ) {
        parent::__construct('The edit of the investment configuration has invalid settings, so nothing changed.');
    }
}
