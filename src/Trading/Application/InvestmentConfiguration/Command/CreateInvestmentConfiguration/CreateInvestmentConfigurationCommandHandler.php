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
        $registry = $this->analyticsApplicationRegistry->known();

        // Created inside the transaction, so that a retried attempt creates a fresh investment configuration.
        $this->transactionManager->transactional(function () use ($command, $registry): void {
            $reference = new InvestmentConfigurationRef($command->reference);
            $newInvestmentConfiguration = InvestmentConfiguration::create(
                $this->investmentConfigurations->nextIdentity(),
                $reference,
                InvestmentConfigurationCurrency::fromCode($command->currency),
                new BrokerageAccount($command->brokerageAccount),
                OrderAmount::of($command->orderAmount, $command->orderAmountCurrency),
                LimitPriceTolerance::fromPercentage($command->limitPriceTolerance),
                $this->authorizedAnalyticsApplications($command->authorizedAnalyticsApplications),
                $registry,
            );
            if ($this->investmentConfigurations->existsWithReference($reference)) {
                throw InvestmentConfigurationRefAlreadyUsedException::forReference($reference);
            }

            $this->investmentConfigurations->add($newInvestmentConfiguration->investmentConfiguration);
            $this->domainEvents->dispatch(new AuditContext($command->actor), $newInvestmentConfiguration->event);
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

        return AuthorizedAnalyticsApplications::of(...$analyticsApplications);
    }
}
