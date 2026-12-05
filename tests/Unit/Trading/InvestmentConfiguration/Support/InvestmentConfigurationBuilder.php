<?php

declare(strict_types=1);

namespace Tests\Unit\Trading\InvestmentConfiguration\Support;

use TradeManeuver\Trading\Domain\InvestmentConfiguration\InvestmentConfiguration;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\ValueObject\AnalyticsApplicationId;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\ValueObject\AuthorizedAnalyticsApplications;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\ValueObject\BrokerageAccount;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\ValueObject\InvestmentConfigurationCurrency;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\ValueObject\InvestmentConfigurationId;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\ValueObject\InvestmentConfigurationRef;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\ValueObject\KnownAnalyticsApplications;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\ValueObject\LimitPriceTolerance;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\ValueObject\OrderAmount;

/**
 * Creates a valid investment configuration; each `with` method changes one value. The registry knows the analytics
 * applications demo-analytics and demo-analytics-2.
 */
final class InvestmentConfigurationBuilder
{
    public const string ID = '019a5a6e-0000-7000-8000-000000000001';

    private OrderAmount $orderAmount;

    private AuthorizedAnalyticsApplications $authorizedAnalyticsApplications;

    private function __construct()
    {
        $this->orderAmount = OrderAmount::of('200.00', 'EUR');
        $this->authorizedAnalyticsApplications = AuthorizedAnalyticsApplications::of(new AnalyticsApplicationId('demo-analytics'));
    }

    public static function anInvestmentConfiguration(): self
    {
        return new self;
    }

    public function withOrderAmount(OrderAmount $orderAmount): self
    {
        $this->orderAmount = $orderAmount;

        return $this;
    }

    public function withAuthorizedAnalyticsApplications(AnalyticsApplicationId ...$analyticsApplications): self
    {
        $this->authorizedAnalyticsApplications = AuthorizedAnalyticsApplications::of(...$analyticsApplications);

        return $this;
    }

    public function create(): InvestmentConfiguration
    {
        return InvestmentConfiguration::create(
            new InvestmentConfigurationId(self::ID),
            new InvestmentConfigurationRef('demo-investment'),
            InvestmentConfigurationCurrency::fromCode('EUR'),
            new BrokerageAccount('DEMO-ACCOUNT-1'),
            $this->orderAmount,
            LimitPriceTolerance::fromPercentage('1.50'),
            $this->authorizedAnalyticsApplications,
            KnownAnalyticsApplications::of(new AnalyticsApplicationId('demo-analytics'), new AnalyticsApplicationId('demo-analytics-2')),
        );
    }

    /**
     * The investment configuration together with the event of its creation.
     */
    public function createNew(): object
    {
        return InvestmentConfiguration::create(
            new InvestmentConfigurationId(self::ID),
            new InvestmentConfigurationRef('demo-investment'),
            InvestmentConfigurationCurrency::fromCode('EUR'),
            new BrokerageAccount('DEMO-ACCOUNT-1'),
            $this->orderAmount,
            LimitPriceTolerance::fromPercentage('1.50'),
            $this->authorizedAnalyticsApplications,
            KnownAnalyticsApplications::of(new AnalyticsApplicationId('demo-analytics'), new AnalyticsApplicationId('demo-analytics-2')),
        );
    }
}
