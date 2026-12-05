<?php

declare(strict_types=1);

namespace Tests\Feature\Trading\InvestmentConfiguration;

use Dom\Element;
use Dom\HTMLDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Trading\Operator\Support\OperatorAccounts;
use Tests\Feature\Trading\Operator\Support\RenderedPanelPages;
use Tests\Feature\Trading\Order\Support\OrdersAwaitingApproval;
use Tests\TestCase;

/**
 * The Investment configuration entry of the panel navigation, which every panel page shows in the mockup's order:
 * after Start and after Orders.
 */
final class InvestmentConfigurationNavigationEntryTest extends TestCase
{
    use OperatorAccounts;
    use OrdersAwaitingApproval;
    use RefreshDatabase;
    use RenderedPanelPages;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createEnrolledOperator();
        $this->addTheInvestmentConfiguration();
    }

    public function test_the_investment_configuration_entry_follows_start_and_orders_and_links_to_the_screen(): void
    {
        foreach (['panel.start', 'panel.orders', 'panel.investment-configuration'] as $page) {
            $entries = $this->navigationEntries($this->panelPageAt($page));

            $this->assertSame(['Start', 'Orders', 'Investment configuration'], $this->labelsOf($entries), sprintf('On %s.', $page));
            $this->assertSame(route('panel.investment-configuration'), $entries[2]->getAttribute('href'));
            $this->assertSame($page === 'panel.investment-configuration' ? 'page' : null, $entries[2]->getAttribute('aria-current'), sprintf('On %s.', $page));
        }
    }

    /**
     * @return list<Element>
     */
    private function navigationEntries(HTMLDocument $page): array
    {
        $entries = [];
        foreach ($page->querySelectorAll('aside nav[aria-label="Panel"] > a') as $entry) {
            $entries[] = $entry;
        }

        return $entries;
    }

    /**
     * The entries' own text, without the count an entry may show.
     *
     * @param  list<Element>  $entries
     * @return list<string>
     */
    private function labelsOf(array $entries): array
    {
        $labels = [];
        foreach ($entries as $entry) {
            $labels[] = trim((string) $entry->firstChild?->textContent);
        }

        return $labels;
    }
}
