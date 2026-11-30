<?php

declare(strict_types=1);

namespace Tests\Unit\Trading\InvestmentConfiguration;

use Closure;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Trading\InvestmentConfiguration\Support\InvestmentConfigurationBuilder;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\Exception\InvalidLimitPriceToleranceException;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\Exception\InvestmentConfigurationException;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\InvestmentConfiguration;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\ValueObject\AnalyticsApplicationId;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\ValueObject\AuthorizedAnalyticsApplications;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\ValueObject\KnownAnalyticsApplications;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\ValueObject\LimitPriceTolerance;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\ValueObject\OrderAmount;

/**
 * The operator's edit of an investment configuration: the order amount, the limit price tolerance, and the authorized
 * analytics applications. The builder's investment configuration has 200.00 EUR, 1.50 %, and demo-analytics.
 */
final class InvestmentConfigurationEditTest extends TestCase
{
    private const string EDITED_AT = '2026-11-09T11:00:00Z';

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function acceptedTolerances(): iterable
    {
        yield 'the lower bound 0 %' => ['0', '0.00'];
        yield 'the upper bound 5 %' => ['5', '5.00'];
    }

    #[DataProvider('acceptedTolerances')]
    public function test_an_edit_accepts_a_limit_price_tolerance_from_0_to_5_percent_inclusive(string $percentage, string $stored): void
    {
        $investmentConfiguration = InvestmentConfigurationBuilder::anInvestmentConfiguration()->create();

        $this->edit($investmentConfiguration, tolerance: LimitPriceTolerance::fromPercentage($percentage));

        $this->assertSame($stored, $investmentConfiguration->state()->limitPriceTolerance->toString());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function rejectedTolerances(): iterable
    {
        yield 'just below 0 %' => ['-0.01'];
        yield 'just above 5 %' => ['5.01'];
    }

    #[DataProvider('rejectedTolerances')]
    public function test_an_edit_rejects_a_limit_price_tolerance_outside_0_to_5_percent_and_changes_nothing(string $percentage): void
    {
        $investmentConfiguration = InvestmentConfigurationBuilder::anInvestmentConfiguration()->create();
        $investmentConfiguration->releaseEvents();

        $this->assertRejected(
            InvalidLimitPriceToleranceException::class,
            fn () => $this->edit($investmentConfiguration, tolerance: LimitPriceTolerance::fromPercentage($percentage)),
            $investmentConfiguration,
        );
    }

    private function edit(
        InvestmentConfiguration $investmentConfiguration,
        ?OrderAmount $orderAmount = null,
        ?LimitPriceTolerance $tolerance = null,
        ?AuthorizedAnalyticsApplications $authorized = null,
        ?KnownAnalyticsApplications $registry = null,
    ): void {
        $investmentConfiguration->edit(
            $orderAmount ?? OrderAmount::of('200.00', 'EUR'),
            $tolerance ?? LimitPriceTolerance::fromPercentage('1.50'),
            $authorized ?? AuthorizedAnalyticsApplications::of(new AnalyticsApplicationId('demo-analytics')),
            $registry ?? self::registry(),
            new DateTimeImmutable(self::EDITED_AT),
        );
    }

    private static function registry(): KnownAnalyticsApplications
    {
        return KnownAnalyticsApplications::of(
            new AnalyticsApplicationId('demo-analytics'),
            new AnalyticsApplicationId('demo-analytics-2'),
        );
    }

    /**
     * @param  class-string<InvestmentConfigurationException>  $exception
     * @param  Closure(): void  $edit
     */
    private function assertRejected(string $exception, Closure $edit, InvestmentConfiguration $investmentConfiguration): void
    {
        $before = $investmentConfiguration->state();
        $thrown = null;
        try {
            $edit();
        } catch (InvestmentConfigurationException $rejection) {
            $thrown = $rejection;
        }

        $this->assertInstanceOf($exception, $thrown);
        $this->assertEquals($before, $investmentConfiguration->state());
        $this->assertSame([], $investmentConfiguration->releaseEvents());
    }
}
