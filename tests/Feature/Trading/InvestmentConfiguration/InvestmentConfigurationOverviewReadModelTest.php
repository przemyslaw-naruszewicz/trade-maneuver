<?php

declare(strict_types=1);

namespace Tests\Feature\Trading\InvestmentConfiguration;

use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use Tests\Unit\Trading\InvestmentConfiguration\Support\InvestmentConfigurationBuilder;
use Throwable;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\Repository\InvestmentConfigurationRepositoryInterface;
use TradeManeuver\Trading\Infrastructure\InvestmentConfiguration\ReadModel\InvestmentConfigurationOverviewReadModel;

final class InvestmentConfigurationOverviewReadModelTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->make(InvestmentConfigurationRepositoryInterface::class)->add(InvestmentConfigurationBuilder::anInvestmentConfiguration()->create());
    }

    public function test_it_shows_the_investment_configuration_with_its_version(): void
    {
        $investmentConfiguration = InvestmentConfigurationOverviewReadModel::query()->sole();

        $this->assertSame(InvestmentConfigurationBuilder::ID, $investmentConfiguration->id);
        $this->assertSame('demo-investment', $investmentConfiguration->reference);
        $this->assertSame('EUR', $investmentConfiguration->currency);
        $this->assertSame('DEMO-ACCOUNT-1', $investmentConfiguration->brokerage_account);
        $this->assertSame('200.00', $investmentConfiguration->order_amount);
        $this->assertSame('1.50', $investmentConfiguration->limit_price_tolerance);
        $this->assertSame(['demo-analytics'], $investmentConfiguration->authorized_analytics_applications);
        $this->assertSame(1, $investmentConfiguration->version);
    }

    /**
     * A complete row of another investment configuration, which the table itself would accept once the first is gone.
     *
     * @return array<string, string|int>
     */
    private static function anotherInvestmentConfiguration(): array
    {
        return [
            'id' => '019a5a6e-0000-7000-8000-000000000002',
            'reference' => 'demo-other',
            'currency' => 'EUR',
            'brokerage_account' => 'DEMO-ACCOUNT-2',
            'order_amount' => '300.00',
            'limit_price_tolerance' => '2.00',
            'authorized_analytics_applications' => '[]',
            'version' => 1,
        ];
    }

    /**
     * @return iterable<string, array{Closure(): mixed}>
     */
    public static function writes(): iterable
    {
        yield 'saving a changed instance' => [static function (): void {
            $investmentConfiguration = InvestmentConfigurationOverviewReadModel::query()->sole();
            $investmentConfiguration->setAttribute('order_amount', '1.00');
            $investmentConfiguration->save();
        }];
        yield 'deleting an instance' => [static fn (): ?bool => InvestmentConfigurationOverviewReadModel::query()->sole()->delete()];
        yield 'creating an instance' => [static function (): void {
            InvestmentConfigurationOverviewReadModel::query()->delete();
            InvestmentConfigurationOverviewReadModel::query()->forceCreate(self::anotherInvestmentConfiguration());
        }];
        yield 'updating through the query builder' => [static fn (): int => InvestmentConfigurationOverviewReadModel::query()->update(['order_amount' => '1.00'])];
        yield 'deleting through the query builder' => [static fn (): mixed => InvestmentConfigurationOverviewReadModel::query()->delete()];
        yield 'inserting through the query builder' => [static fn (): bool => InvestmentConfigurationOverviewReadModel::query()->insert(self::anotherInvestmentConfiguration())];
        yield 'truncating through the query builder' => [static function (): void {
            InvestmentConfigurationOverviewReadModel::query()->truncate();
        }];
    }

    /**
     * @param  Closure(): mixed  $write
     */
    #[DataProvider('writes')]
    public function test_a_write_through_the_read_model_throws_and_changes_nothing(Closure $write): void
    {
        $before = DB::table('trading_investment_configurations')->get()->all();

        $thrown = null;
        try {
            // A savepoint keeps the test's transaction usable after PostgreSQL refuses the write.
            DB::transaction($write);
        } catch (Throwable $exception) {
            $thrown = $exception;
        }

        $this->assertNotNull($thrown, 'The write was expected to throw.');
        $this->assertEquals($before, DB::table('trading_investment_configurations')->get()->all());
    }
}
