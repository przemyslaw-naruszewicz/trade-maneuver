<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Application\InvestmentConfiguration\Command\EditInvestmentConfiguration;

use Psr\Clock\ClockInterface;
use TradeManeuver\Trading\Application\Audit\AuditContext;
use TradeManeuver\Trading\Application\Port\AnalyticsApplicationRegistryInterface;
use TradeManeuver\Trading\Application\Port\DomainEventBusInterface;
use TradeManeuver\Trading\Application\Port\TransactionManagerInterface;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\Repository\InvestmentConfigurationRepositoryInterface;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\ValueObject\AnalyticsApplicationId;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\ValueObject\AuthorizedAnalyticsApplications;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\ValueObject\InvestmentConfigurationId;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\ValueObject\LimitPriceTolerance;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\ValueObject\OrderAmount;
use TradeManeuver\Trading\Domain\Operator\ValueObject\OperatorId;

/**
 * Edits an investment configuration in one transaction with the handlers of its domain events. Trade signal evaluation
 * reads the investment configuration when it runs, so the edit applies to trade signals evaluated afterwards.
 */
final readonly class EditInvestmentConfigurationCommandHandler
{
    public function __construct(
        private InvestmentConfigurationRepositoryInterface $investmentConfigurations,
        private AnalyticsApplicationRegistryInterface $analyticsApplicationRegistry,
        private DomainEventBusInterface $domainEvents,
        private ClockInterface $clock,
        private TransactionManagerInterface $transactionManager,
    ) {}

    public function handle(EditInvestmentConfigurationCommand $command): void
    {
        $id = new InvestmentConfigurationId($command->investmentConfigurationId);
        $context = AuditContext::ofOperator(new OperatorId($command->operatorId));
        $tolerance = LimitPriceTolerance::fromPercentage($command->limitPriceTolerance);
        $authorized = $this->authorizedAnalyticsApplications($command->authorizedAnalyticsApplications);
        $registry = $this->analyticsApplicationRegistry->known();

        $this->transactionManager->transactional(function () use ($id, $command, $tolerance, $authorized, $registry, $context): void {
            $investmentConfiguration = $this->investmentConfigurations->getAtVersion($id, $command->version);
            $orderAmount = OrderAmount::of($command->orderAmount, $investmentConfiguration->currency()->code());
            $investmentConfiguration->edit($orderAmount, $tolerance, $authorized, $registry, $this->clock->now());
            $this->investmentConfigurations->save($investmentConfiguration);
            $this->domainEvents->dispatch($context, ...$investmentConfiguration->releaseEvents());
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
