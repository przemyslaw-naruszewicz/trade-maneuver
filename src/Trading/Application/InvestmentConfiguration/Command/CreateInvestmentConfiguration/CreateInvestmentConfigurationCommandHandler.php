<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Application\InvestmentConfiguration\Command\CreateInvestmentConfiguration;

use TradeManeuver\Trading\Application\Audit\AuditContext;
use TradeManeuver\Trading\Application\Port\AnalyticsApplicationRegistryInterface;
use TradeManeuver\Trading\Application\Port\DomainEventBusInterface;
use TradeManeuver\Trading\Application\Port\TransactionManagerInterface;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\Exception\InvestmentConfigurationRefAlreadyUsedException;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\InvestmentConfiguration;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\Repository\InvestmentConfigurationRepositoryInterface;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\ValueObject\AnalyticsApplicationId;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\ValueObject\AuthorizedAnalyticsApplications;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\ValueObject\BrokerageAccount;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\ValueObject\InvestmentConfigurationCurrency;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\ValueObject\InvestmentConfigurationRef;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\ValueObject\LimitPriceTolerance;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\ValueObject\OrderAmount;

final readonly class CreateInvestmentConfigurationCommandHandler
{
    public function __construct(
        private InvestmentConfigurationRepositoryInterface $investmentConfigurations,
        private DomainEventBusInterface $domainEvents,
        private AnalyticsApplicationRegistryInterface $analyticsApplicationRegistry,
        private TransactionManagerInterface $transactionManager,
    ) {}

    public function handle(CreateInvestmentConfigurationCommand $command): void
    {
        $reference = new InvestmentConfigurationRef($command->reference);
        $investmentConfiguration = InvestmentConfiguration::create(
            $this->investmentConfigurations->nextIdentity(),
            $reference,
            InvestmentConfigurationCurrency::fromCode($command->currency),
            new BrokerageAccount($command->brokerageAccount),
            OrderAmount::of($command->orderAmount, $command->orderAmountCurrency),
            LimitPriceTolerance::fromPercentage($command->limitPriceTolerance),
            $this->authorizedAnalyticsApplications($command->authorizedAnalyticsApplications),
            $this->analyticsApplicationRegistry->known(),
        );

        $this->transactionManager->transactional(function () use ($investmentConfiguration, $reference, $command): void {
            if ($this->investmentConfigurations->existsWithReference($reference)) {
                throw InvestmentConfigurationRefAlreadyUsedException::forReference($reference);
            }

            $this->investmentConfigurations->add($investmentConfiguration);
            $this->domainEvents->dispatch(new AuditContext($command->actor), ...$investmentConfiguration->releaseEvents());
        });
    }

    /**
     * @param  list<string>  $identifiers
     */
    private function authorizedAnalyticsApplications(array $identifiers): AuthorizedAnalyticsApplications
    {
        $analyticsApplications = [];
        foreach ($identifiers as $identifier) {
            $analyticsApplications[] = new AnalyticsApplicationId($identifier);
        }
        $authorized = AuthorizedAnalyticsApplications::of(...$analyticsApplications);
        $this->analyticsApplicationRegistry->known()->assertIncludesAll($authorized);

        return $authorized;
    }
}
