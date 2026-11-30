<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Ui\Livewire;

use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

#[Layout('trading.components.layouts.panel')]
#[Title('Investment configuration')]
final class EditInvestmentConfiguration extends Component
{
    public function render(): View
    {
        return view('trading.livewire.edit-investment-configuration');
    }
}
