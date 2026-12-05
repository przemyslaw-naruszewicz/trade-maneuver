<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Application\InvestmentConfiguration\Command\EditInvestmentConfiguration;

/**
 * The operator's edit of an investment configuration, based on the version the operator saw. The order amount is in
 * the investment configuration's currency. The currency and the brokerage account cannot change, so the command has no
 * place for them.
 */
final readonly class EditInvestmentConfigurationCommand
{
    /**
     * @param  list<string>  $authorizedAnalyticsApplications
     */
    public function __construct(
        public string $investmentConfigurationId,
        public int $version,
        public string $operatorId,
        public string $orderAmount,
        public string $limitPriceTolerance,
        public array $authorizedAnalyticsApplications,
    ) {}
}
