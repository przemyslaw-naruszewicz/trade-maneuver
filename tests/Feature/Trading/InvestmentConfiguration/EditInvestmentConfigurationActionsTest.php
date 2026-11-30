<?php

declare(strict_types=1);

namespace Tests\Feature\Trading\InvestmentConfiguration;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Trading\Operator\Support\LivewireComponentRoots;
use Tests\Feature\Trading\Operator\Support\OperatorAccounts;
use Tests\Feature\Trading\Operator\Support\RenderedPanelPages;
use Tests\Feature\Trading\Order\Support\OrdersAwaitingApproval;
use Tests\TestCase;

/**
 * The save action of the investment configuration screen, sent as the browser sends it: as a request to the Livewire
 * update endpoint with the snapshot of the rendered screen. The builder's investment configuration has 200.00 EUR,
 * 1.50 %, and demo-analytics.
 */
final class EditInvestmentConfigurationActionsTest extends TestCase
{
    use LivewireComponentRoots;
    use OperatorAccounts;
    use OrdersAwaitingApproval;
    use RefreshDatabase;
    use RenderedPanelPages;

    private const array EDIT = [
        'orderAmount' => '250.00',
        'limitPriceTolerance' => '0.75',
        'authorizedAnalyticsApplications' => ['demo-analytics', 'demo-analytics-2'],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        config(['trading.analytics_applications' => [
            ['id' => 'demo-analytics', 'rabbitmq_user' => 'demo-analytics'],
            ['id' => 'demo-analytics-2', 'rabbitmq_user' => 'demo-analytics-2'],
        ]]);
        $this->travelTo(CarbonImmutable::parse('2026-11-09T11:00:00Z'));
        $this->createEnrolledOperator();
        $this->addTheInvestmentConfiguration();
    }

    public function test_the_save_action_edits_the_investment_configuration_as_the_logged_in_operator(): void
    {
        $this->sendSave($this->screenSnapshot(), self::EDIT)->assertOk();

        $investmentConfiguration = DB::table('trading_investment_configurations')->sole();
        $this->assertSame('250.00', $investmentConfiguration->order_amount);
        $this->assertSame('0.75', $investmentConfiguration->limit_price_tolerance);
        $this->assertSame(['demo-analytics', 'demo-analytics-2'], json_decode((string) $investmentConfiguration->authorized_analytics_applications, true, 512, JSON_THROW_ON_ERROR));
        $this->assertSame(2, $investmentConfiguration->version);
        $this->assertSame(
            ['operator:'.$this->operatorModel()->id],
            DB::table('trading_audit_records')->where('action', 'edited')->distinct()->pluck('actor')->all(),
        );
    }

    private function screenSnapshot(): string
    {
        return (string) $this->componentRoot($this->panelPageAt('panel.investment-configuration'), 'trading.edit-investment-configuration')->getAttribute('wire:snapshot');
    }

    /**
     * Sends the property updates and the save call in one update request of the screen, with the session CSRF token
     * unless another token, or none, is given.
     *
     * @param  array<string, mixed>  $updates
     * @return TestResponse<Response>
     */
    private function sendSave(string $snapshot, array $updates, ?string $token = ''): TestResponse
    {
        $payload = ['components' => [[
            'snapshot' => $snapshot,
            'updates' => $updates,
            'calls' => [['path' => '', 'method' => 'save', 'params' => []]],
        ]]];
        if ($token !== null) {
            $payload['_token'] = $token === '' ? session()->token() : $token;
        }

        return $this->withHeaders(['X-Livewire' => '1'])->postJson(app('livewire')->getUpdateUri(), $payload);
    }
}
