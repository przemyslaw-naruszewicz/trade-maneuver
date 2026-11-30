<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Domain\InvestmentConfiguration\ValueObject;

/**
 * The analytics applications of the registry, which deployment configuration supplies. An investment configuration
 * authorizes only analytics applications from it.
 */
final readonly class KnownAnalyticsApplications
{
    /**
     * @param  list<AnalyticsApplicationId>  $analyticsApplications
     */
    private function __construct(private array $analyticsApplications) {}

    public static function of(AnalyticsApplicationId ...$analyticsApplications): self
    {
        return new self(array_values($analyticsApplications));
    }
}
