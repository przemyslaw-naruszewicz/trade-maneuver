<?php

declare(strict_types=1);

namespace Tests\Feature\Trading\InvestmentConfiguration;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;
use Tests\Unit\Trading\InvestmentConfiguration\Support\InvestmentConfigurationBuilder;
use TradeManeuver\Trading\Application\InvestmentConfiguration\Command\EditInvestmentConfiguration\EditInvestmentConfigurationCommand;
use TradeManeuver\Trading\Application\InvestmentConfiguration\Command\EditInvestmentConfiguration\EditInvestmentConfigurationCommandHandler;
use TradeManeuver\Trading\Application\InvestmentConfiguration\Exception\InvalidInvestmentConfigurationEditException;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\Repository\InvestmentConfigurationRepositoryInterface;

/**
 * The audit trail of an edit through the application boundary: one record for each changed setting, with the operator,
 * the time of the edit, and the previous and the new value. The builder's investment configuration has 200.00 EUR,
 * 1.50 %, and demo-analytics.
 */
final class EditInvestmentConfigurationAuditTest extends TestCase
{
    use RefreshDatabase;

    private const string OPERATOR_ID = '019a5a6e-0000-7000-8000-0000000000d1';

    private const string EDITED_AT = '2026-11-09T11:00:00.123456Z';

    protected function setUp(): void
    {
        parent::setUp();

        config(['trading.analytics_applications' => [
            ['id' => 'demo-analytics', 'rabbitmq_user' => 'demo-analytics'],
            ['id' => 'demo-analytics-2', 'rabbitmq_user' => 'demo-analytics-2'],
        ]]);
        $this->app->make(InvestmentConfigurationRepositoryInterface::class)->add(InvestmentConfigurationBuilder::anInvestmentConfiguration()->create());
        $this->travelTo(CarbonImmutable::parse(self::EDITED_AT));
    }

    public function test_each_changed_setting_is_audited_with_the_operator_the_time_and_the_previous_and_the_new_value(): void
    {
        $this->edit('250.00', '2.00', ['demo-analytics-2', 'demo-analytics']);

        // jsonb stores object keys in its own order, so the keys of each record are compared without their order.
        $this->assertEquals([
            ['field' => 'orderAmount', 'previousValue' => '200.00', 'value' => '250.00', 'currency' => 'EUR'],
            ['field' => 'limitPriceTolerance', 'previousValue' => '1.50', 'value' => '2.00'],
            ['field' => 'authorizedAnalyticsApplications', 'previousValue' => ['demo-analytics'], 'value' => ['demo-analytics', 'demo-analytics-2']],
        ], $this->editedRecordValues());
    }

    public function test_an_edit_is_logged(): void
    {
        $log = Log::spy();

        $this->edit('250.00', '1.50', ['demo-analytics']);

        $log->shouldHaveReceived('info', ['The operator edited the investment configuration.', ['investmentConfigurationId' => InvestmentConfigurationBuilder::ID]])->once();
    }

    public function test_an_edit_with_invalid_settings_names_them_and_is_not_audited(): void
    {
        try {
            $this->edit('0.00', '7.50', ['demo-analytics']);
            $this->fail('The edit was expected to be refused.');
        } catch (InvalidInvestmentConfigurationEditException $invalid) {
            $this->assertSame('The edit of the investment configuration has invalid settings, so nothing changed.', $invalid->getMessage());
            $this->assertNotNull($invalid->orderAmount);
            $this->assertNotNull($invalid->limitPriceTolerance);
        }

        $this->assertSame([], $this->editedRecordValues());
    }

    public function test_only_the_changed_setting_is_audited(): void
    {
        $this->edit('200.00', '0.75', ['demo-analytics']);

        $this->assertEquals([
            ['field' => 'limitPriceTolerance', 'previousValue' => '1.50', 'value' => '0.75'],
        ], $this->editedRecordValues());
    }

    public function test_an_edit_that_changes_nothing_is_not_audited(): void
    {
        $this->edit('200', '1.5', ['demo-analytics']);

        $this->assertSame([], $this->editedRecordValues());
    }

    /**
     * @param  list<string>  $authorizedAnalyticsApplications
     */
    private function edit(string $orderAmount, string $tolerance, array $authorizedAnalyticsApplications): void
    {
        $this->app->make(EditInvestmentConfigurationCommandHandler::class)->handle(new EditInvestmentConfigurationCommand(
            InvestmentConfigurationBuilder::ID,
            1,
            self::OPERATOR_ID,
            $orderAmount,
            $tolerance,
            $authorizedAnalyticsApplications,
        ));
    }

    /**
     * The values of the edit records, after checking that each has the operator, the time, and the entity.
     *
     * @return list<array<string, mixed>>
     */
    private function editedRecordValues(): array
    {
        $values = [];
        foreach (DB::table('trading_audit_records')->where('action', 'edited')->orderBy('id')->get() as $record) {
            $this->assertSame('operator:'.self::OPERATOR_ID, $record->actor);
            $this->assertTrue(CarbonImmutable::parse(self::EDITED_AT)->equalTo(CarbonImmutable::parse($record->occurred_at)), 'The record was expected at the time of the edit.');
            $this->assertSame('investment_configuration', $record->entity_type);
            $this->assertSame(InvestmentConfigurationBuilder::ID, $record->entity_id);
            $stored = json_decode((string) $record->values, true, 512, JSON_THROW_ON_ERROR);
            $this->assertIsArray($stored);
            $values[] = $stored;
        }

        return $values;
    }
}
