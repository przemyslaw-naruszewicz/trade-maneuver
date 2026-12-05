<?php

declare(strict_types=1);

namespace Tests\Unit\Trading\InvestmentConfiguration;

use Closure;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;
use Tests\Unit\Trading\InvestmentConfiguration\Support\InvestmentConfigurationBuilder;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\Event\InvestmentConfigurationEdited;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\Exception\InvalidLimitPriceToleranceException;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\Exception\InvalidOrderAmountException;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\Exception\InvestmentConfigurationException;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\Exception\OrderAmountCurrencyMismatchException;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\Exception\UnknownAnalyticsApplicationException;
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

    public function test_an_edit_accepts_an_order_amount_of_0_01_eur(): void
    {
        $investmentConfiguration = InvestmentConfigurationBuilder::anInvestmentConfiguration()->create();

        $this->edit($investmentConfiguration, orderAmount: OrderAmount::of('0.01', 'EUR'));

        $orderAmount = $investmentConfiguration->state()->orderAmount;
        $this->assertSame('0.01', $orderAmount->amount());
        $this->assertSame('EUR', $orderAmount->currency()->getCurrencyCode());
    }

    /**
     * @return iterable<string, array{class-string<InvestmentConfigurationException>, Closure(): OrderAmount}>
     */
    public static function rejectedOrderAmounts(): iterable
    {
        yield 'zero' => [InvalidOrderAmountException::class, static fn (): OrderAmount => OrderAmount::of('0.00', 'EUR')];
        yield 'a negative amount' => [InvalidOrderAmountException::class, static fn (): OrderAmount => OrderAmount::of('-0.01', 'EUR')];
        yield 'another currency' => [OrderAmountCurrencyMismatchException::class, static fn (): OrderAmount => OrderAmount::of('200.00', 'USD')];
        yield 'three decimal places' => [InvalidOrderAmountException::class, static fn (): OrderAmount => OrderAmount::of('200.001', 'EUR')];
    }

    /**
     * @param  class-string<InvestmentConfigurationException>  $exception
     * @param  Closure(): OrderAmount  $orderAmount
     */
    #[DataProvider('rejectedOrderAmounts')]
    public function test_an_edit_rejects_an_order_amount_that_is_not_greater_than_zero_in_eur_with_two_decimal_places_and_changes_nothing(string $exception, Closure $orderAmount): void
    {
        $investmentConfiguration = InvestmentConfigurationBuilder::anInvestmentConfiguration()->create();
        $investmentConfiguration->releaseEvents();

        $this->assertRejected(
            $exception,
            fn () => $this->edit($investmentConfiguration, orderAmount: $orderAmount(), tolerance: LimitPriceTolerance::fromPercentage('2.00')),
            $investmentConfiguration,
        );
    }

    public function test_an_edit_accepts_analytics_applications_from_the_registry(): void
    {
        $investmentConfiguration = InvestmentConfigurationBuilder::anInvestmentConfiguration()->create();

        $this->edit($investmentConfiguration, authorized: AuthorizedAnalyticsApplications::of(new AnalyticsApplicationId('demo-analytics-2')));

        $this->assertSame(['demo-analytics-2'], $investmentConfiguration->state()->authorizedAnalyticsApplications->identifiers());
        $this->assertTrue($investmentConfiguration->authorizes(new AnalyticsApplicationId('demo-analytics-2')));
        $this->assertFalse($investmentConfiguration->authorizes(new AnalyticsApplicationId('demo-analytics')));
    }

    public function test_an_edit_accepts_no_authorized_analytics_application(): void
    {
        $investmentConfiguration = InvestmentConfigurationBuilder::anInvestmentConfiguration()->create();

        $this->edit($investmentConfiguration, authorized: AuthorizedAnalyticsApplications::of());

        $this->assertSame([], $investmentConfiguration->state()->authorizedAnalyticsApplications->identifiers());
    }

    public function test_an_edit_rejects_an_analytics_application_outside_the_registry_and_changes_nothing(): void
    {
        $investmentConfiguration = InvestmentConfigurationBuilder::anInvestmentConfiguration()->create();
        $investmentConfiguration->releaseEvents();

        $this->assertRejected(
            UnknownAnalyticsApplicationException::class,
            fn () => $this->edit(
                $investmentConfiguration,
                orderAmount: OrderAmount::of('250.00', 'EUR'),
                authorized: AuthorizedAnalyticsApplications::of(new AnalyticsApplicationId('demo-analytics'), new AnalyticsApplicationId('demo-unknown')),
            ),
            $investmentConfiguration,
        );
    }

    public function test_an_edit_keeps_the_reference_the_currency_and_the_brokerage_account_which_cannot_change(): void
    {
        $investmentConfiguration = InvestmentConfigurationBuilder::anInvestmentConfiguration()->create();

        $this->edit(
            $investmentConfiguration,
            orderAmount: OrderAmount::of('2000.00', 'EUR'),
            tolerance: LimitPriceTolerance::fromPercentage('1.00'),
            authorized: AuthorizedAnalyticsApplications::of(),
        );

        $state = $investmentConfiguration->state();
        $this->assertSame('demo-investment', $state->reference->toString());
        $this->assertSame('EUR', $state->currency->code());
        $this->assertSame('DEMO-ACCOUNT-1', $state->brokerageAccount->identifier());
        foreach (['id', 'reference', 'currency', 'brokerageAccount'] as $unchangeable) {
            $this->assertTrue((new ReflectionProperty(InvestmentConfiguration::class, $unchangeable))->isReadOnly(), $unchangeable.' must not change after creation.');
        }
    }

    public function test_an_edit_records_one_investment_configuration_edited_event_with_the_previous_and_the_new_values(): void
    {
        $investmentConfiguration = InvestmentConfigurationBuilder::anInvestmentConfiguration()->create();
        $investmentConfiguration->releaseEvents();

        $this->edit(
            $investmentConfiguration,
            orderAmount: OrderAmount::of('250.00', 'EUR'),
            authorized: AuthorizedAnalyticsApplications::of(new AnalyticsApplicationId('demo-analytics'), new AnalyticsApplicationId('demo-analytics-2')),
        );

        $events = $investmentConfiguration->releaseEvents();
        $this->assertCount(1, $events);
        $event = $events[0];
        $this->assertInstanceOf(InvestmentConfigurationEdited::class, $event);
        $this->assertSame(InvestmentConfigurationBuilder::ID, $event->id->toString());
        $this->assertSame('200.00', $event->previousOrderAmount->amount());
        $this->assertSame('250.00', $event->orderAmount->amount());
        $this->assertTrue($event->orderAmountChanged());
        $this->assertSame('1.50', $event->previousLimitPriceTolerance->toString());
        $this->assertSame('1.50', $event->limitPriceTolerance->toString());
        $this->assertFalse($event->limitPriceToleranceChanged());
        $this->assertSame(['demo-analytics'], $event->previousAuthorizedAnalyticsApplications->identifiers());
        $this->assertSame(['demo-analytics', 'demo-analytics-2'], $event->authorizedAnalyticsApplications->identifiers());
        $this->assertTrue($event->authorizedAnalyticsApplicationsChanged());
        $this->assertEquals(new DateTimeImmutable(self::EDITED_AT), $event->editedAt);
        $this->assertSame([], $investmentConfiguration->releaseEvents());
    }

    public function test_an_edit_that_changes_only_the_limit_price_tolerance_marks_only_that_change(): void
    {
        $investmentConfiguration = InvestmentConfigurationBuilder::anInvestmentConfiguration()->create();
        $investmentConfiguration->releaseEvents();

        $this->edit($investmentConfiguration, tolerance: LimitPriceTolerance::fromPercentage('1.5'));
        $this->assertSame([], $investmentConfiguration->releaseEvents(), '1.5 % is the stored 1.50 %, so nothing changed.');
        $this->edit($investmentConfiguration, tolerance: LimitPriceTolerance::fromPercentage('2.00'));

        $event = $investmentConfiguration->releaseEvents()[0] ?? null;
        $this->assertInstanceOf(InvestmentConfigurationEdited::class, $event);
        $this->assertFalse($event->orderAmountChanged());
        $this->assertTrue($event->limitPriceToleranceChanged());
        $this->assertFalse($event->authorizedAnalyticsApplicationsChanged());
    }

    public function test_an_edit_that_changes_nothing_records_no_event(): void
    {
        $investmentConfiguration = InvestmentConfigurationBuilder::anInvestmentConfiguration()->create();
        $investmentConfiguration->releaseEvents();

        $this->edit($investmentConfiguration, orderAmount: OrderAmount::of('200', 'EUR'));

        $this->assertSame([], $investmentConfiguration->releaseEvents());
    }

    public function test_the_edited_event_is_readonly(): void
    {
        $this->assertTrue((new ReflectionClass(InvestmentConfigurationEdited::class))->isReadOnly());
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
