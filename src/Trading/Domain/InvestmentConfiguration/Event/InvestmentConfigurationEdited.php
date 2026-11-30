<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Domain\InvestmentConfiguration\Event;

use DateTimeImmutable;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\ValueObject\AuthorizedAnalyticsApplications;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\ValueObject\InvestmentConfigurationId;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\ValueObject\LimitPriceTolerance;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\ValueObject\OrderAmount;

final readonly class InvestmentConfigurationEdited
{
    public function __construct(
        public InvestmentConfigurationId $id,
        public OrderAmount $previousOrderAmount,
        public OrderAmount $orderAmount,
        public LimitPriceTolerance $previousLimitPriceTolerance,
        public LimitPriceTolerance $limitPriceTolerance,
        public AuthorizedAnalyticsApplications $previousAuthorizedAnalyticsApplications,
        public AuthorizedAnalyticsApplications $authorizedAnalyticsApplications,
        public DateTimeImmutable $editedAt,
    ) {}

    public function orderAmountChanged(): bool
    {
        return false;
    }

    public function limitPriceToleranceChanged(): bool
    {
        return false;
    }

    public function authorizedAnalyticsApplicationsChanged(): bool
    {
        return false;
    }
}
