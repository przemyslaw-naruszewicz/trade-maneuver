<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Application\InvestmentConfiguration\Command\EditInvestmentConfiguration;

use Psr\Clock\ClockInterface;
use TradeManeuver\Trading\Application\Audit\AuditContext;
use TradeManeuver\Trading\Application\InvestmentConfiguration\Exception\InvalidInvestmentConfigurationEditException;
use TradeManeuver\Trading\Application\Port\AnalyticsApplicationRegistryInterface;
use TradeManeuver\Trading\Application\Port\DomainEventBusInterface;
use TradeManeuver\Trading\Application\Port\TransactionManagerInterface;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\Exception\InvalidAnalyticsApplicationIdException;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\Exception\InvalidLimitPriceToleranceException;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\Exception\InvalidOrderAmountException;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\Exception\UnknownAnalyticsApplicationException;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\InvestmentConfiguration;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\Repository\Exception\InvestmentConfigurationChangedConcurrentlyException;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\Repository\Exception\InvestmentConfigurationDoesNotExistException;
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

    /**
     * @throws InvalidInvestmentConfigurationEditException
     * @throws InvalidAnalyticsApplicationIdException
     * @throws UnknownAnalyticsApplicationException
     * @throws InvestmentConfigurationChangedConcurrentlyException when another edit saved after the command's version
     * @throws InvestmentConfigurationDoesNotExistException
     */
    public function handle(EditInvestmentConfigurationCommand $command): void
    {
        $id = new InvestmentConfigurationId($command->investmentConfigurationId);
        $context = AuditContext::ofOperator(new OperatorId($command->operatorId));
        $authorized = $this->authorizedAnalyticsApplications($command->authorizedAnalyticsApplications);
        $registry = $this->analyticsApplicationRegistry->known();

        $this->transactionManager->transactional(function () use ($id, $command, $authorized, $registry, $context): void {
            $investmentConfiguration = $this->investmentConfigurations->getAtVersion($id, $command->version);
            [$orderAmount, $tolerance] = $this->orderSettingsOf($command, $investmentConfiguration);
            $edited = $investmentConfiguration->edit($orderAmount, $tolerance, $authorized, $registry, $this->clock->now());
            $this->investmentConfigurations->save($investmentConfiguration);
            if ($edited !== null) {
                $this->domainEvents->dispatch($context, $edited);
            }
        });
    }

    /**
     * The order amount, in the investment configuration's currency, and the limit price tolerance of the command.
     *
     * @return array{OrderAmount, LimitPriceTolerance}
     *
     * @throws InvalidInvestmentConfigurationEditException with each of the two that is invalid
     */
    private function orderSettingsOf(EditInvestmentConfigurationCommand $command, InvestmentConfiguration $investmentConfiguration): array
    {
        $orderAmount = null;
        $invalidOrderAmount = null;
        try {
            $orderAmount = OrderAmount::of($command->orderAmount, $investmentConfiguration->currency()->code());
        } catch (InvalidOrderAmountException $invalid) {
            $invalidOrderAmount = $invalid;
        }
        $tolerance = null;
        $invalidTolerance = null;
        try {
            $tolerance = LimitPriceTolerance::fromPercentage($command->limitPriceTolerance);
        } catch (InvalidLimitPriceToleranceException $invalid) {
            $invalidTolerance = $invalid;
        }
        if ($orderAmount === null || $tolerance === null) {
            throw new InvalidInvestmentConfigurationEditException($invalidOrderAmount, $invalidTolerance);
        }

        return [$orderAmount, $tolerance];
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
