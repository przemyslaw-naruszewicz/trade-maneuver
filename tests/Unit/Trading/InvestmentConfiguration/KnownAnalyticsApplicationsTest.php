<?php

declare(strict_types=1);

namespace Tests\Unit\Trading\InvestmentConfiguration;

use PHPUnit\Framework\TestCase;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\Exception\UnknownAnalyticsApplicationException;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\ValueObject\AnalyticsApplicationId;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\ValueObject\AuthorizedAnalyticsApplications;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\ValueObject\KnownAnalyticsApplications;

final class KnownAnalyticsApplicationsTest extends TestCase
{
    public function test_the_identifiers_are_unique_and_in_identifier_order(): void
    {
        $known = KnownAnalyticsApplications::of(
            new AnalyticsApplicationId('demo-research'),
            new AnalyticsApplicationId('demo-analytics'),
            new AnalyticsApplicationId('demo-research'),
        );

        $this->assertSame(['demo-analytics', 'demo-research'], $known->identifiers());
    }

    public function test_it_accepts_authorized_analytics_applications_that_it_all_includes(): void
    {
        $known = KnownAnalyticsApplications::of(new AnalyticsApplicationId('demo-analytics'), new AnalyticsApplicationId('demo-research'));

        $known->assertIncludesAll(AuthorizedAnalyticsApplications::of(new AnalyticsApplicationId('demo-research')));
        $known->assertIncludesAll(AuthorizedAnalyticsApplications::of());

        $this->addToAssertionCount(1);
    }

    public function test_it_names_the_first_authorized_analytics_application_that_it_lacks(): void
    {
        $known = KnownAnalyticsApplications::of(new AnalyticsApplicationId('demo-analytics'));

        $this->expectException(UnknownAnalyticsApplicationException::class);
        $this->expectExceptionMessage('The analytics application "demo-unknown" is not in the registry of known analytics applications.');

        $known->assertIncludesAll(AuthorizedAnalyticsApplications::of(new AnalyticsApplicationId('demo-analytics'), new AnalyticsApplicationId('demo-unknown')));
    }
}
