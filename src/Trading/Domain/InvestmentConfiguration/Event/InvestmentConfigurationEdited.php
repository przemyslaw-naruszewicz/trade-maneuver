<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Domain\InvestmentConfiguration\Event;

use DateTimeImmutable;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\ValueObject\AuthorizedAnalyticsApplications;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\ValueObject\InvestmentConfigurationId;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\ValueObject\LimitPriceTolerance;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\ValueObject\OrderAmount;

/**
 * The operator edited an investment configuration, with the previous and the new value of each editable setting.
 */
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
        return ! $this->orderAmount->isEqualTo($this->previousOrderAmount);
    }

    public function limitPriceToleranceChanged(): bool
    {
        return ! $this->limitPriceTolerance->isEqualTo($this->previousLimitPriceTolerance);
    }

    public function authorizedAnalyticsApplicationsChanged(): bool
    {
        return ! $this->authorizedAnalyticsApplications->isEqualTo($this->previousAuthorizedAnalyticsApplications);
    }
}
