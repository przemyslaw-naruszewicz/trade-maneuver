<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Application\InvestmentConfiguration\Command\EditInvestmentConfiguration;

use TradeManeuver\Trading\Application\Audit\AuditContext;
use TradeManeuver\Trading\Application\Port\CommandInterface;
use TradeManeuver\Trading\Domain\Operator\ValueObject\OperatorId;

/**
 * The operator's edit of an investment configuration, based on the version the operator saw. The order amount is in
 * the investment configuration's currency. The currency and the brokerage account cannot change, so the command has no
 * place for them.
 *
 * @implements CommandInterface<null>
 */
final readonly class EditInvestmentConfigurationCommand implements CommandInterface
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

    public function auditContext(): AuditContext
    {
        return AuditContext::ofOperator(new OperatorId($this->operatorId));
    }
}
