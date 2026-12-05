<?php

declare(strict_types=1);

namespace Tests\Feature\Trading\InvestmentConfiguration;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Component;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Trading\Operator\Support\OperatorAccounts;
use Tests\Feature\Trading\Order\Support\OrdersAwaitingApproval;
use Tests\TestCase;
use TradeManeuver\Trading\Ui\Livewire\EditInvestmentConfiguration;

/**
 * The validation errors of the investment configuration screen. On invalid input the screen shows the errors at their
 * fields, in the words of investment-configuration-errors.html where it shows them, and saves nothing. The builder's
 * investment configuration has 200.00 EUR, 1.50 %, and demo-analytics.
 */
final class InvestmentConfigurationScreenValidationTest extends TestCase
{
    use OperatorAccounts;
    use OrdersAwaitingApproval;
    use RefreshDatabase;

    private const string NOT_GREATER_THAN_ZERO = 'Enter an amount greater than zero.';

    private const string AMOUNT_FORMAT = 'Enter an amount with at most two decimal places, such as 200.00.';

    private const string OUT_OF_RANGE = 'Enter a value from 0 % to 5 %.';

    private const string PERCENTAGE_FORMAT = 'Enter a percentage with at most two decimal places, such as 0.50.';

    protected function setUp(): void
    {
        parent::setUp();

        config(['trading.analytics_applications' => [
            ['id' => 'demo-analytics', 'rabbitmq_user' => 'demo-analytics'],
            ['id' => 'demo-analytics-2', 'rabbitmq_user' => 'demo-analytics-2'],
        ]]);
        $this->createEnrolledOperator();
        $this->addTheInvestmentConfiguration();
    }

    public function test_an_order_amount_of_zero_and_a_tolerance_of_7_50_percent_show_both_field_errors_and_save_nothing(): void
    {
        $screen = $this->saveWith('0.00', '7.50');

        $screen->assertHasErrors(['orderAmount', 'limitPriceTolerance']);
        $this->assertSame(self::NOT_GREATER_THAN_ZERO, $screen->errors()->first('orderAmount'));
        $this->assertSame(self::OUT_OF_RANGE, $screen->errors()->first('limitPriceTolerance'));
        $screen->assertSeeHtml('<p class="field-error" id="order-amount-error">'.self::NOT_GREATER_THAN_ZERO.'</p>');
        $screen->assertSeeHtml('<p class="field-error" id="limit-price-tolerance-error">'.self::OUT_OF_RANGE.'</p>');
        $screen->assertSet('orderAmount', '0.00')->assertSet('limitPriceTolerance', '7.50');
        $this->assertNothingSaved();
    }

    /**
     * @return iterable<string, array{string, string, string, string}>
     */
    public static function invalidInput(): iterable
    {
        yield 'a negative amount' => ['-0.01', '1.50', 'orderAmount', self::NOT_GREATER_THAN_ZERO];
        yield 'an amount with three decimal places' => ['200.001', '1.50', 'orderAmount', self::AMOUNT_FORMAT];
        yield 'an amount that is not a number' => ['two hundred', '1.50', 'orderAmount', self::AMOUNT_FORMAT];
        yield 'an empty amount' => ['', '1.50', 'orderAmount', self::AMOUNT_FORMAT];
        yield 'a tolerance below 0 %' => ['200.00', '-0.01', 'limitPriceTolerance', self::OUT_OF_RANGE];
        yield 'a tolerance with three decimal places' => ['200.00', '1.505', 'limitPriceTolerance', self::PERCENTAGE_FORMAT];
        yield 'a tolerance that is not a number' => ['200.00', 'half', 'limitPriceTolerance', self::PERCENTAGE_FORMAT];
        yield 'an empty tolerance' => ['200.00', '', 'limitPriceTolerance', self::PERCENTAGE_FORMAT];
    }

    #[DataProvider('invalidInput')]
    public function test_invalid_input_shows_its_field_error_and_saves_nothing(string $orderAmount, string $tolerance, string $field, string $message): void
    {
        $screen = $this->saveWith($orderAmount, $tolerance);

        $this->assertSame([$field => [$message]], $screen->errors()->toArray());
        $this->assertNothingSaved();
    }

    /**
     * @return iterable<string, array{list<mixed>}>
     */
    public static function analyticsApplicationsOutsideTheRegistry(): iterable
    {
        yield 'an unknown analytics application' => [['demo-unknown']];
        yield 'an empty identifier' => [['']];
        yield 'a value that is not text' => [[7]];
    }

    /**
     * @param  list<mixed>  $authorizedAnalyticsApplications
     */
    #[DataProvider('analyticsApplicationsOutsideTheRegistry')]
    public function test_an_analytics_application_outside_the_registry_shows_an_error_and_saves_nothing(array $authorizedAnalyticsApplications): void
    {
        $screen = Livewire::actingAs($this->operatorModel())
            ->test(EditInvestmentConfiguration::class)
            ->set('authorizedAnalyticsApplications', $authorizedAnalyticsApplications)
            ->call('save');

        $this->assertSame(['authorizedAnalyticsApplications' => ['Choose analytics applications from the list.']], $screen->errors()->toArray());
        $screen->assertSet('authorizedAnalyticsApplications', $authorizedAnalyticsApplications);
        $this->assertNothingSaved();
    }

    public function test_the_screen_offers_the_registry_and_the_authorized_analytics_applications_once_each_in_identifier_order(): void
    {
        DB::table('trading_investment_configurations')->update(['authorized_analytics_applications' => json_encode(['demo-b-retired', 'demo-analytics', 'demo-a-retired'])]);

        $screen = Livewire::actingAs($this->operatorModel())->test(EditInvestmentConfiguration::class);

        $this->assertSame(['demo-a-retired', 'demo-analytics', 'demo-analytics-2', 'demo-b-retired'], $screen->viewData('analyticsApplications'));
    }

    public function test_after_a_save_the_screen_shows_the_saved_version_so_that_its_next_save_succeeds(): void
    {
        $screen = Livewire::actingAs($this->operatorModel())->test(EditInvestmentConfiguration::class);

        $screen->set('orderAmount', '250')->call('save')->assertHasNoErrors();
        $screen->assertSet('version', 2)->assertSet('orderAmount', '250.00');
        $screen->set('limitPriceTolerance', '2.00')->call('save')->assertHasNoErrors()->assertSet('notice', null);

        $investmentConfiguration = DB::table('trading_investment_configurations')->sole();
        $this->assertSame('250.00', $investmentConfiguration->order_amount);
        $this->assertSame('2.00', $investmentConfiguration->limit_price_tolerance);
        $this->assertSame(3, $investmentConfiguration->version);
    }

    public function test_a_save_after_another_save_shows_that_the_investment_configuration_changed_and_saves_nothing(): void
    {
        $first = Livewire::actingAs($this->operatorModel())->test(EditInvestmentConfiguration::class);
        $second = Livewire::actingAs($this->operatorModel())->test(EditInvestmentConfiguration::class);
        $first->set('orderAmount', '250.00')->call('save')->assertHasNoErrors();

        $second->set('limitPriceTolerance', '2.00')->call('save');

        $second->assertSeeHtml('This investment configuration changed after you opened it, so nothing was saved. Reload to see the current values.');
        $second->assertSeeHtml('href="'.route('panel.investment-configuration').'"');
        $second->assertSet('limitPriceTolerance', '2.00')->assertSet('version', 1);
        $investmentConfiguration = DB::table('trading_investment_configurations')->sole();
        $this->assertSame('250.00', $investmentConfiguration->order_amount);
        $this->assertSame('1.50', $investmentConfiguration->limit_price_tolerance);
    }

    /**
     * @return Testable<Component>
     */
    private function saveWith(string $orderAmount, string $tolerance): Testable
    {
        return Livewire::actingAs($this->operatorModel())
            ->test(EditInvestmentConfiguration::class)
            ->set('orderAmount', $orderAmount)
            ->set('limitPriceTolerance', $tolerance)
            ->call('save');
    }

    private function assertNothingSaved(): void
    {
        $investmentConfiguration = DB::table('trading_investment_configurations')->sole();
        $this->assertSame('200.00', $investmentConfiguration->order_amount);
        $this->assertSame('1.50', $investmentConfiguration->limit_price_tolerance);
        $this->assertSame(['demo-analytics'], json_decode((string) $investmentConfiguration->authorized_analytics_applications, true, 512, JSON_THROW_ON_ERROR));
        $this->assertSame(1, $investmentConfiguration->version);
        $this->assertSame(0, DB::table('trading_audit_records')->where('action', 'edited')->count());
    }
}
