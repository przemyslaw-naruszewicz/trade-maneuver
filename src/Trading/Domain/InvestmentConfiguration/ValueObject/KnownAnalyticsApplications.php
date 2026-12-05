<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Domain\InvestmentConfiguration\ValueObject;

use TradeManeuver\Trading\Domain\InvestmentConfiguration\Exception\UnknownAnalyticsApplicationException;

/**
 * The analytics applications of the registry, which deployment configuration supplies. An investment configuration
 * authorizes only analytics applications from it.
 */
final readonly class KnownAnalyticsApplications
{
    /**
     * @param  array<string, AnalyticsApplicationId>  $analyticsApplications  by identifier, in identifier order
     */
    private function __construct(private array $analyticsApplications) {}

    public static function of(AnalyticsApplicationId ...$analyticsApplications): self
    {
        $byIdentifier = [];
        foreach ($analyticsApplications as $analyticsApplication) {
            $byIdentifier[$analyticsApplication->toString()] = $analyticsApplication;
        }
        ksort($byIdentifier, SORT_STRING);

        return new self($byIdentifier);
    }

    /**
     * @return list<string>
     */
    public function identifiers(): array
    {
        return array_keys($this->analyticsApplications);
    }

    /**
     * @throws UnknownAnalyticsApplicationException for the first analytics application that the registry lacks
     */
    public function assertIncludesAll(AuthorizedAnalyticsApplications $authorized): void
    {
        foreach ($authorized->all() as $analyticsApplication) {
            if (! array_key_exists($analyticsApplication->toString(), $this->analyticsApplications)) {
                throw UnknownAnalyticsApplicationException::forAnalyticsApplication($analyticsApplication);
            }
        }
    }
}
