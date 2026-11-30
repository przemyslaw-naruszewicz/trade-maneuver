<?php

declare(strict_types=1);

namespace Tests\Behat\Trading;

use Behat\Behat\Context\Context;
use Behat\Behat\Hook\Scope\BeforeScenarioScope;
use Behat\Hook\BeforeScenario;
use Behat\Step\When;
use Illuminate\Support\Facades\DB;
use TradeManeuver\Trading\Application\InvestmentConfiguration\Command\EditInvestmentConfiguration\EditInvestmentConfigurationCommand;
use TradeManeuver\Trading\Application\InvestmentConfiguration\Command\EditInvestmentConfiguration\EditInvestmentConfigurationCommandHandler;

/**
 * The operator's edits of the investment configuration, through their application command, based on its current
 * version. The investment configuration comes from the steps of TradeSignalIntakeContext, whose application this
 * context uses.
 */
final class InvestmentConfigurationEditContext implements Context
{
    private const string OPERATOR_ID = '019a5a6e-0000-7000-8000-0000000000d1';

    private TradeSignalIntakeContext $intake;

    #[BeforeScenario]
    public function gatherContexts(BeforeScenarioScope $scope): void
    {
        $environment = $scope->getEnvironment();
        assert(method_exists($environment, 'getContext'));
        $this->intake = $environment->getContext(TradeSignalIntakeContext::class);
    }

    #[When('the operator edits the investment configuration to the order amount :orderAmount EUR and the limit price tolerance :tolerance %')]
    public function theOperatorEditsTheOrderSettings(string $orderAmount, string $tolerance): void
    {
        $current = DB::table('trading_investment_configurations')->sole();
        $this->edit($orderAmount, $tolerance, json_decode((string) $current->authorized_analytics_applications, true, 512, JSON_THROW_ON_ERROR));
    }

    #[When('the operator edits the investment configuration to authorize only the analytics application :analyticsApplication')]
    public function theOperatorAuthorizesOnly(string $analyticsApplication): void
    {
        $current = DB::table('trading_investment_configurations')->sole();
        $this->edit((string) $current->order_amount, (string) $current->limit_price_tolerance, [$analyticsApplication]);
    }

    /**
     * @param  list<string>  $authorizedAnalyticsApplications
     */
    private function edit(string $orderAmount, string $tolerance, array $authorizedAnalyticsApplications): void
    {
        $current = DB::table('trading_investment_configurations')->sole();
        $this->intake->application()->make(EditInvestmentConfigurationCommandHandler::class)->handle(new EditInvestmentConfigurationCommand(
            (string) $current->id,
            (int) $current->version,
            self::OPERATOR_ID,
            $orderAmount,
            $tolerance,
            $authorizedAnalyticsApplications,
        ));
    }
}
