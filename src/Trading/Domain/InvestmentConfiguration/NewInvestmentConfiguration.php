<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Domain\InvestmentConfiguration;

use TradeManeuver\Trading\Domain\InvestmentConfiguration\Event\InvestmentConfigurationCreated;

/**
 * A new investment configuration together with the event of its creation, which the use case dispatches after adding
 * the investment configuration.
 */
final readonly class NewInvestmentConfiguration
{
    public function __construct(
        public InvestmentConfiguration $investmentConfiguration,
        public InvestmentConfigurationCreated $event,
    ) {}
}
