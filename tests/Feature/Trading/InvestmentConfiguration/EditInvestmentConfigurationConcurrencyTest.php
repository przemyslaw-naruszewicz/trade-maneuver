<?php

declare(strict_types=1);

namespace Tests\Feature\Trading\InvestmentConfiguration;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Process\InvokedProcess;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;
use Tests\Unit\Trading\InvestmentConfiguration\Support\InvestmentConfigurationBuilder;
use Throwable;
use TradeManeuver\Trading\Application\InvestmentConfiguration\Command\EditInvestmentConfiguration\EditInvestmentConfigurationCommand;
use TradeManeuver\Trading\Application\InvestmentConfiguration\Command\EditInvestmentConfiguration\EditInvestmentConfigurationCommandHandler;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\Repository\Exception\InvestmentConfigurationChangedConcurrentlyException;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\Repository\InvestmentConfigurationRepositoryInterface;

/**
 * The optimistic version check of an edit. An edit is based on the version the operator saw; once another edit saved
 * the investment configuration, an edit based on an earlier version changes nothing and writes no audit record, both
 * when that version is stale before it loads and when another connection saves while it runs.
 */
final class EditInvestmentConfigurationConcurrencyTest extends TestCase
{
    use DatabaseTruncation;

    private const string OPERATOR_ID = '019a5a6e-0000-7000-8000-0000000000d1';

    private const int WAIT_ATTEMPTS = 100;

    protected function setUp(): void
    {
        parent::setUp();

        config(['trading.analytics_applications' => [['id' => 'demo-analytics', 'rabbitmq_user' => 'demo-analytics']]]);
        $this->travelTo(CarbonImmutable::parse('2026-11-09T11:00:00Z'));
        $this->app->make(InvestmentConfigurationRepositoryInterface::class)->add(InvestmentConfigurationBuilder::anInvestmentConfiguration()->create());
    }

    protected function tearDown(): void
    {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        DB::unprepared('TRUNCATE trading_orders, trading_trade_signal_evaluation_steps, trading_trade_signals, trading_investment_configurations, trading_audit_records');

        parent::tearDown();
    }

    public function test_an_edit_based_on_a_stale_version_is_refused_without_changes_or_audit_records(): void
    {
        $this->edit(1, '250.00');

        $thrown = null;
        try {
            $this->edit(1, '400.00');
        } catch (Throwable $exception) {
            $thrown = $exception;
        }

        $this->assertInstanceOf(InvestmentConfigurationChangedConcurrentlyException::class, $thrown);
        $this->assertSame('250.00', DB::table('trading_investment_configurations')->value('order_amount'));
        $this->assertSame(['200.00'], $this->auditedPreviousOrderAmounts());
    }

    public function test_an_edit_that_another_connection_saves_first_is_refused_without_changes_or_audit_records(): void
    {
        DB::beginTransaction();
        $this->edit(1, '250.00');

        $second = $this->startEditingInAnotherConnection(1);
        $secondWaited = $this->waitUntilWaitingOrFinished($second);
        DB::commit();
        $output = $second->wait()->output();

        $this->assertSame('InvestmentConfigurationChangedConcurrentlyException', $output, $second->latestErrorOutput());
        $this->assertTrue($secondWaited, 'The second connection was expected to wait for the first edit of the investment configuration row.');
        $this->assertSame('250.00', DB::table('trading_investment_configurations')->value('order_amount'));
        $this->assertSame(['200.00'], $this->auditedPreviousOrderAmounts());
    }

    private function edit(int $version, string $orderAmount): void
    {
        $this->app->make(EditInvestmentConfigurationCommandHandler::class)->handle(new EditInvestmentConfigurationCommand(
            InvestmentConfigurationBuilder::ID,
            $version,
            self::OPERATOR_ID,
            $orderAmount,
            '1.50',
            ['demo-analytics'],
        ));
    }

    /**
     * @return list<string>
     */
    private function auditedPreviousOrderAmounts(): array
    {
        $previous = [];
        foreach (DB::table('trading_audit_records')->where('action', 'edited')->orderBy('id')->pluck('values') as $values) {
            $previous[] = json_decode((string) $values, true, 512, JSON_THROW_ON_ERROR)['previousValue'];
        }

        return $previous;
    }

    private function startEditingInAnotherConnection(int $version): InvokedProcess
    {
        return Process::path(base_path())
            ->env([
                'APP_ENV' => 'testing',
                'DB_CONNECTION' => 'pgsql',
                'DB_DATABASE' => (string) DB::connection()->getDatabaseName(),
            ])
            ->timeout(60)
            ->start([PHP_BINARY, 'tests/Feature/Trading/InvestmentConfiguration/Support/edit-investment-configuration.php', InvestmentConfigurationBuilder::ID, (string) $version]);
    }

    /**
     * @return bool whether the process waits for a lock that another transaction holds
     */
    private function waitUntilWaitingOrFinished(InvokedProcess $process): bool
    {
        for ($attempt = 0; $attempt < self::WAIT_ATTEMPTS; $attempt++) {
            if ((int) DB::scalar("SELECT count(*) FROM pg_locks WHERE locktype = 'transactionid' AND NOT granted") > 0) {
                return true;
            }
            if (! $process->running()) {
                return false;
            }
            usleep(50_000);
        }

        return false;
    }
}
