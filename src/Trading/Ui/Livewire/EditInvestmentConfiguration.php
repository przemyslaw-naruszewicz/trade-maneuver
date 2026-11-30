<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Ui\Livewire;

use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use TradeManeuver\Trading\Application\InvestmentConfiguration\Command\EditInvestmentConfiguration\EditInvestmentConfigurationCommandHandler;
use TradeManeuver\Trading\Infrastructure\InvestmentConfiguration\ReadModel\InvestmentConfigurationOverviewReadModel;

#[Layout('trading.components.layouts.panel')]
#[Title('Investment configuration')]
final class EditInvestmentConfiguration extends Component
{
    #[Locked]
    public string $investmentConfigurationId = '';

    #[Locked]
    public int $version = 0;

    public string $orderAmount = '';

    public string $limitPriceTolerance = '';

    /** @var list<string> */
    public array $authorizedAnalyticsApplications = [];

    public ?string $notice = null;

    public function mount(): void
    {
        $investmentConfiguration = InvestmentConfigurationOverviewReadModel::query()->first();
        if ($investmentConfiguration === null) {
            return;
        }
        $this->investmentConfigurationId = $investmentConfiguration->id;
        $this->version = $investmentConfiguration->version;
        $this->orderAmount = $investmentConfiguration->order_amount;
        $this->limitPriceTolerance = $investmentConfiguration->limit_price_tolerance;
        $this->authorizedAnalyticsApplications = $investmentConfiguration->authorized_analytics_applications;
    }

    public function save(EditInvestmentConfigurationCommandHandler $editInvestmentConfiguration): void {}

    public function render(): View
    {
        return view('trading.livewire.edit-investment-configuration');
    }
}
