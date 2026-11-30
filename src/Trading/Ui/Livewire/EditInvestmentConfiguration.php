<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Ui\Livewire;

use Closure;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use TradeManeuver\Trading\Application\InvestmentConfiguration\Command\EditInvestmentConfiguration\EditInvestmentConfigurationCommand;
use TradeManeuver\Trading\Application\InvestmentConfiguration\Command\EditInvestmentConfiguration\EditInvestmentConfigurationCommandHandler;
use TradeManeuver\Trading\Application\InvestmentConfiguration\Exception\InvalidInvestmentConfigurationEditException;
use TradeManeuver\Trading\Application\Port\AnalyticsApplicationRegistryInterface;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\Exception\InvalidAnalyticsApplicationIdException;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\Exception\UnknownAnalyticsApplicationException;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\Repository\Exception\InvestmentConfigurationChangedConcurrentlyException;
use TradeManeuver\Trading\Infrastructure\InvestmentConfiguration\ReadModel\InvestmentConfigurationOverviewReadModel;

/**
 * The investment configuration screen: the reference, the currency, and the brokerage account read-only, and the form
 * that edits the order amount, the limit price tolerance, and the authorized analytics applications. The screen
 * checks that the two amounts are decimal numbers with at most two decimal places; the investment configuration
 * enforces its own rules. A save is based on the version the screen showed, so a save after another one changes
 * nothing.
 */
#[Layout('trading.components.layouts.panel')]
#[Title('Investment configuration')]
final class EditInvestmentConfiguration extends Component
{
    public const string ORDER_AMOUNT_FORMAT = 'Enter an amount with at most two decimal places, such as 200.00.';

    public const string ORDER_AMOUNT_NOT_GREATER_THAN_ZERO = 'Enter an amount greater than zero.';

    public const string TOLERANCE_FORMAT = 'Enter a percentage with at most two decimal places, such as 0.50.';

    public const string TOLERANCE_OUT_OF_RANGE = 'Enter a value from 0 % to 5 %.';

    public const string UNKNOWN_ANALYTICS_APPLICATION = 'Choose analytics applications from the list.';

    public const string CHANGED = 'This investment configuration changed after you opened it, so nothing was saved. Reload to see the current values.';

    private const string DECIMAL_WITH_AT_MOST_TWO_PLACES = '/^-?\d+(\.\d{1,2})?$/D';

    #[Locked]
    public string $investmentConfigurationId = '';

    /** The version the screen shows, which a save is based on. */
    #[Locked]
    public int $version = 0;

    public string $orderAmount = '';

    public string $limitPriceTolerance = '';

    /** @var list<string> */
    public array $authorizedAnalyticsApplications = [];

    /** The message about the last save that changed nothing because of another save, if any. */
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

    public function save(EditInvestmentConfigurationCommandHandler $editInvestmentConfiguration): void
    {
        if ($this->investmentConfigurationId === '') {
            return;
        }
        $this->notice = null;
        $this->validate($this->formatRules(), $this->formatMessages());

        try {
            $editInvestmentConfiguration->handle(new EditInvestmentConfigurationCommand(
                $this->investmentConfigurationId,
                $this->version,
                (string) auth()->id(),
                $this->orderAmount,
                $this->limitPriceTolerance,
                $this->authorizedAnalyticsApplications,
            ));
        } catch (InvalidInvestmentConfigurationEditException $invalid) {
            if ($invalid->orderAmount !== null) {
                $this->addError('orderAmount', self::ORDER_AMOUNT_NOT_GREATER_THAN_ZERO);
            }
            if ($invalid->limitPriceTolerance !== null) {
                $this->addError('limitPriceTolerance', self::TOLERANCE_OUT_OF_RANGE);
            }

            return;
        } catch (UnknownAnalyticsApplicationException|InvalidAnalyticsApplicationIdException) {
            $this->addError('authorizedAnalyticsApplications', self::UNKNOWN_ANALYTICS_APPLICATION);

            return;
        } catch (InvestmentConfigurationChangedConcurrentlyException) {
            $this->notice = self::CHANGED;

            return;
        }
        $this->mount();
    }

    public function render(AnalyticsApplicationRegistryInterface $analyticsApplicationRegistry): View
    {
        $investmentConfiguration = InvestmentConfigurationOverviewReadModel::query()->first();
        // An authorized analytics application that the registry no longer lists stays visible, so that the operator
        // sees it and can remove it.
        $choices = array_unique([...$analyticsApplicationRegistry->known()->identifiers(), ...$this->authorizedAnalyticsApplications]);
        sort($choices, SORT_STRING);

        return view('trading.livewire.edit-investment-configuration', [
            'investmentConfiguration' => $investmentConfiguration,
            'analyticsApplications' => $choices,
        ]);
    }

    /**
     * The form of the input: the investment configuration decides whether the values are valid settings.
     *
     * @return array<string, list<string|Closure>>
     */
    private function formatRules(): array
    {
        return [
            'orderAmount' => ['required', 'regex:'.self::DECIMAL_WITH_AT_MOST_TWO_PLACES],
            'limitPriceTolerance' => ['required', 'regex:'.self::DECIMAL_WITH_AT_MOST_TWO_PLACES],
            // One rule for the whole list, so that its error shows at the list of analytics applications.
            'authorizedAnalyticsApplications' => [function (string $attribute, array $value, Closure $fail): void {
                if (array_filter($value, fn (mixed $identifier): bool => ! is_string($identifier)) !== []) {
                    $fail(self::UNKNOWN_ANALYTICS_APPLICATION);
                }
            }],
        ];
    }

    /**
     * @return array<string, string>
     */
    private function formatMessages(): array
    {
        return [
            'orderAmount.required' => self::ORDER_AMOUNT_FORMAT,
            'orderAmount.regex' => self::ORDER_AMOUNT_FORMAT,
            'limitPriceTolerance.required' => self::TOLERANCE_FORMAT,
            'limitPriceTolerance.regex' => self::TOLERANCE_FORMAT,
        ];
    }
}
