<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Application\InvestmentConfiguration\Command\CreateInvestmentConfiguration;

use TradeManeuver\Trading\Application\Audit\AuditContext;
use TradeManeuver\Trading\Application\Port\CommandInterface;

/**
 * @implements CommandInterface<null>
 */
final readonly class CreateInvestmentConfigurationCommand implements CommandInterface
{
    /**
     * @param  list<string>  $authorizedAnalyticsApplications
     */
    public function __construct(
        public string $actor,
        public string $reference,
        public string $currency,
        public string $brokerageAccount,
        public string $orderAmount,
        public string $orderAmountCurrency,
        public string $limitPriceTolerance,
        public array $authorizedAnalyticsApplications,
    ) {}

    public function auditContext(): AuditContext
    {
        return new AuditContext($this->actor);
    }
}
