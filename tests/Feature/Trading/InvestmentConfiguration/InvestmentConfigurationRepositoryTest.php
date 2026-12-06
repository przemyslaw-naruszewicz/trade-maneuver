<?php

declare(strict_types=1);

namespace Tests\Feature\Trading\InvestmentConfiguration;

use DateTimeImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
use Tests\Unit\Trading\InvestmentConfiguration\Support\InvestmentConfigurationBuilder;
use Tests\Unit\Trading\Support\TestDomainEventRecorder;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\InvestmentConfiguration;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\Repository\Exception\InvestmentConfigurationChangedConcurrentlyException;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\Repository\Exception\InvestmentConfigurationDoesNotExistException;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\Repository\InvestmentConfigurationRepositoryInterface;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\ValueObject\AnalyticsApplicationId;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\ValueObject\AuthorizedAnalyticsApplications;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\ValueObject\BrokerageAccount;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\ValueObject\InvestmentConfigurationCurrency;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\ValueObject\InvestmentConfigurationId;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\ValueObject\InvestmentConfigurationRef;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\ValueObject\KnownAnalyticsApplications;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\ValueObject\LimitPriceTolerance;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\ValueObject\OrderAmount;

final class InvestmentConfigurationRepositoryTest extends TestCase
{
    use RefreshDatabase;

    // Seventeen integer digits: a conversion through float would change the last digits.
    private const string ORDER_AMOUNT = '12345678901234567.89';

    public function test_a_round_trip_preserves_exact_amounts_and_the_authorized_set(): void
    {
        $repository = $this->app->make(InvestmentConfigurationRepositoryInterface::class);
        $investmentConfiguration = InvestmentConfiguration::create(
            $repository->nextIdentity(),
            new InvestmentConfigurationRef('demo-investment'),
            InvestmentConfigurationCurrency::fromCode('EUR'),
            new BrokerageAccount('DEMO-ACCOUNT-1'),
            OrderAmount::of(self::ORDER_AMOUNT, 'EUR'),
            LimitPriceTolerance::fromPercentage('4.99'),
            AuthorizedAnalyticsApplications::of(
                new AnalyticsApplicationId('demo-research'),
                new AnalyticsApplicationId('demo-analytics'),
            ),
            KnownAnalyticsApplications::of(
                new AnalyticsApplicationId('demo-research'),
                new AnalyticsApplicationId('demo-analytics'),
            ),
            new TestDomainEventRecorder,
        );

        $repository->add($investmentConfiguration);
        $reloaded = $repository->get($investmentConfiguration->id());

        $state = $reloaded->state();
        $this->assertSame($investmentConfiguration->id()->toString(), $reloaded->id()->toString());
        $this->assertSame('demo-investment', $state->reference->toString());
        $this->assertSame('EUR', $state->currency->code());
        $this->assertSame('DEMO-ACCOUNT-1', $state->brokerageAccount->identifier());
        $this->assertSame(self::ORDER_AMOUNT, $state->orderAmount->amount());
        $this->assertSame('EUR', $state->orderAmount->currency()->getCurrencyCode());
        $this->assertSame('4.99', $state->limitPriceTolerance->toString());
        $this->assertSame(['demo-analytics', 'demo-research'], $state->authorizedAnalyticsApplications->identifiers());
    }

    public function test_amounts_are_stored_in_exact_numeric_columns(): void
    {
        $this->app->make(InvestmentConfigurationRepositoryInterface::class)->add(InvestmentConfiguration::create(
            $this->app->make(InvestmentConfigurationRepositoryInterface::class)->nextIdentity(),
            new InvestmentConfigurationRef('demo-investment'),
            InvestmentConfigurationCurrency::fromCode('EUR'),
            new BrokerageAccount('DEMO-ACCOUNT-1'),
            OrderAmount::of(self::ORDER_AMOUNT, 'EUR'),
            LimitPriceTolerance::fromPercentage('4.99'),
            AuthorizedAnalyticsApplications::of(),
            KnownAnalyticsApplications::of(),
            new TestDomainEventRecorder,
        ));

        $stored = DB::selectOne(<<<'SQL'
            SELECT pg_typeof(order_amount)::text AS order_amount_type, order_amount::text AS order_amount,
                pg_typeof(limit_price_tolerance)::text AS tolerance_type, limit_price_tolerance::text AS tolerance
            FROM trading_investment_configurations
            SQL);

        $this->assertSame('numeric', $stored->order_amount_type);
        $this->assertSame(self::ORDER_AMOUNT, $stored->order_amount);
        $this->assertSame('numeric', $stored->tolerance_type);
        $this->assertSame('4.99', $stored->tolerance);
    }

    public function test_an_investment_configuration_is_found_by_its_reference(): void
    {
        $repository = $this->app->make(InvestmentConfigurationRepositoryInterface::class);
        $investmentConfiguration = InvestmentConfiguration::create(
            $repository->nextIdentity(),
            new InvestmentConfigurationRef('demo-investment'),
            InvestmentConfigurationCurrency::fromCode('EUR'),
            new BrokerageAccount('DEMO-ACCOUNT-1'),
            OrderAmount::of('200.00', 'EUR'),
            LimitPriceTolerance::fromPercentage('1.50'),
            AuthorizedAnalyticsApplications::of(new AnalyticsApplicationId('demo-analytics')),
            KnownAnalyticsApplications::of(new AnalyticsApplicationId('demo-analytics')),
            new TestDomainEventRecorder,
        );
        $repository->add($investmentConfiguration);

        $found = $repository->findByReference(new InvestmentConfigurationRef('demo-investment'));

        $this->assertNotNull($found);
        $this->assertSame($investmentConfiguration->id()->toString(), $found->id()->toString());
        $this->assertTrue($found->authorizes(new AnalyticsApplicationId('demo-analytics')));
        $this->assertNull($repository->findByReference(new InvestmentConfigurationRef('demo-unknown')));
    }

    public function test_getting_an_unknown_investment_configuration_fails(): void
    {
        $repository = $this->app->make(InvestmentConfigurationRepositoryInterface::class);

        $this->expectException(InvestmentConfigurationDoesNotExistException::class);

        $repository->get($repository->nextIdentity());
    }

    public function test_an_added_investment_configuration_is_at_version_1_and_each_save_increments_the_version(): void
    {
        $repository = $this->app->make(InvestmentConfigurationRepositoryInterface::class);
        $repository->add(InvestmentConfigurationBuilder::anInvestmentConfiguration()->create());
        $id = new InvestmentConfigurationId(InvestmentConfigurationBuilder::ID);

        $loaded = $repository->getAtVersion($id, 1);
        $this->assertSame(1, $loaded->state()->version);
        $loaded->edit(
            OrderAmount::of('250.00', 'EUR'),
            LimitPriceTolerance::fromPercentage('0.75'),
            AuthorizedAnalyticsApplications::of(),
            KnownAnalyticsApplications::of(),
            new DateTimeImmutable('2026-11-09T11:00:00Z'),
            new TestDomainEventRecorder,
        );
        $repository->save($loaded);

        $reloaded = $repository->getAtVersion($id, 2)->state();
        $this->assertSame(2, $reloaded->version);
        $this->assertSame('250.00', $reloaded->orderAmount->amount());
        $this->assertSame('0.75', $reloaded->limitPriceTolerance->toString());
        $this->assertSame([], $reloaded->authorizedAnalyticsApplications->identifiers());
        $this->assertSame('demo-investment', $reloaded->reference->toString());
        $this->assertSame('DEMO-ACCOUNT-1', $reloaded->brokerageAccount->identifier());
    }

    public function test_loading_at_an_earlier_version_fails(): void
    {
        $repository = $this->app->make(InvestmentConfigurationRepositoryInterface::class);
        $repository->add(InvestmentConfigurationBuilder::anInvestmentConfiguration()->create());
        $repository->save($repository->getAtVersion(new InvestmentConfigurationId(InvestmentConfigurationBuilder::ID), 1));

        $this->expectException(InvestmentConfigurationChangedConcurrentlyException::class);

        $repository->getAtVersion(new InvestmentConfigurationId(InvestmentConfigurationBuilder::ID), 1);
    }

    public function test_saving_an_investment_configuration_that_does_not_exist_fails(): void
    {
        $repository = $this->app->make(InvestmentConfigurationRepositoryInterface::class);

        $this->expectException(InvestmentConfigurationDoesNotExistException::class);

        $repository->save(InvestmentConfigurationBuilder::anInvestmentConfiguration()->create());
    }
}
