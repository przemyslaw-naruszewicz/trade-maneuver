<?php

declare(strict_types=1);

namespace Tests\Feature\Trading\Order;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Component;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Feature\Trading\Operator\Support\OperatorAccounts;
use Tests\Feature\Trading\Order\Support\OrderDecisions;
use Tests\Feature\Trading\Order\Support\OrdersAwaitingApproval;
use Tests\Support\Trading\DeterministicBrokerGateway;
use Tests\Support\Trading\DeterministicTradingSessionCalendar;
use Tests\TestCase;
use TradeManeuver\Trading\Application\Order\Command\CancelOrder\CancelOrderCommand;
use TradeManeuver\Trading\Application\Port\BrokerGatewayInterface;
use TradeManeuver\Trading\Application\Port\CommandBusInterface;
use TradeManeuver\Trading\Application\Port\TradingSessionCalendarInterface;
use TradeManeuver\Trading\Application\Workflow\OrderSubmission\OrderSubmissionOrchestrator;
use TradeManeuver\Trading\Application\Workflow\SignalValidityEnd\SignalValidityEndOrchestrator;
use TradeManeuver\Trading\Domain\Order\ValueObject\OrderId;
use TradeManeuver\Trading\Ui\Livewire\Orders;

/**
 * The orders screen across updates while the operator cancels orders: the confirmations it keeps open, the messages of
 * cancellations that change nothing, and the reason of a cancelling order. The deterministic broker gateway fills
 * every order for DEMO_B in parts of 12 and 4 units, and the deterministic trading session calendar has DEMO open.
 */
final class OrderScreenCancellationTest extends TestCase
{
    use OperatorAccounts;
    use OrderDecisions;
    use OrdersAwaitingApproval;
    use RefreshDatabase;

    private DeterministicBrokerGateway $brokerGateway;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-11-09T11:00:00Z'));
        $this->brokerGateway = new DeterministicBrokerGateway;
        $this->brokerGateway->fillInParts('DEMO_B', 12, 4);
        $this->app->instance(BrokerGatewayInterface::class, $this->brokerGateway);
        $this->app->instance(TradingSessionCalendarInterface::class, new DeterministicTradingSessionCalendar);
        $this->createEnrolledOperator();
        $this->addTheInvestmentConfiguration();
        $this->addOrder('DEMO_A', '2026-11-10T16:00:00Z', '10.83');
        $this->approveOrderOf('DEMO_A');
        $this->addOrder('DEMO_B', '2026-11-10T17:00:00Z', '35.00');
        $this->approveOrderOf('DEMO_B');
        $this->app->make(OrderSubmissionOrchestrator::class)->submit(new OrderId($this->orderIdOf('DEMO_B')));
        $this->brokerGateway->deliverFills($this->app->make(CommandBusInterface::class));
        DB::table('jobs')->delete();
    }

    public function test_the_approved_and_the_open_order_have_a_cancel_button_each(): void
    {
        $this->screen()
            ->assertSeeHtml('wire:click="openCancellation(\''.$this->orderIdOf('DEMO_A').'\')"')
            ->assertSeeHtml('wire:click="openCancellation(\''.$this->orderIdOf('DEMO_B').'\')"')
            ->assertSeeHtml('aria-label="Cancel the order for DEMO_A"');
    }

    public function test_the_confirmations_ask_whether_to_cancel_the_open_and_the_approved_order(): void
    {
        $this->screen()
            ->call('openCancellation', $this->orderIdOf('DEMO_B'))
            ->call('openCancellation', $this->orderIdOf('DEMO_A'))
            ->assertSeeTextInOrder([
                'Cancel the open order for DEMO_B?',
                'Trade Maneuver requests cancellation at the broker. 12 of 28 are already executed and stay executed.',
                'Cancel order',
                'Keep order',
            ])
            ->assertSeeTextInOrder([
                'Cancel the approved order for DEMO_A?',
                'It has not been submitted, so it never reaches the broker.',
            ])
            ->assertSeeHtml('<tr class="inline-confirm"');
    }

    public function test_the_confirmation_of_an_open_order_with_nothing_executed_mentions_no_executed_units(): void
    {
        $this->addOrder('DEMO_C', '2026-11-10T18:00:00Z', '27.00');
        $this->approveOrderOf('DEMO_C');
        $this->app->make(OrderSubmissionOrchestrator::class)->submit(new OrderId($this->orderIdOf('DEMO_C')));

        $this->screen()->call('openCancellation', $this->orderIdOf('DEMO_C'))
            ->assertSeeTextInOrder(['Cancel the open order for DEMO_C?', 'Trade Maneuver requests cancellation at the broker.', 'Cancel order'])
            ->assertDontSeeText('are already executed and stay executed');
    }

    public function test_an_order_cancelling_at_the_end_of_signal_validity_shows_that_reason(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-10T17:00:00Z'));
        $this->app->make(SignalValidityEndOrchestrator::class)->endSignalValidityOfOrders();

        $this->screen()->assertSeeHtmlInOrder(['DEMO_B', '<span class="status status-cancelling">Cancelling</span>', '<span class="note mt-1 block">Reason: end of signal validity</span>']);
    }

    public function test_an_update_keeps_the_open_confirmation(): void
    {
        $demoB = $this->orderIdOf('DEMO_B');
        $screen = $this->screen()->call('openCancellation', $demoB);

        $this->travelTo(CarbonImmutable::parse('2026-11-09T11:00:30Z'));
        $this->addOrder('DEMO_C', '2026-11-10T18:00:00Z');
        $screen->call('$refresh');

        $screen->assertSet('cancellations', [$demoB => true])
            ->assertSeeText('Live, updated 11:00:30 UTC')
            ->assertSeeText('Cancel the open order for DEMO_B?')
            ->assertSeeText('DEMO_C');
    }

    public function test_keep_order_closes_the_confirmation_and_leaves_the_order_unchanged(): void
    {
        $demoA = $this->orderIdOf('DEMO_A');

        $this->screen()->call('openCancellation', $demoA)->call('close', $demoA)
            ->assertSet('cancellations', [])
            ->assertDontSeeText('Cancel the approved order for DEMO_A?');

        $this->assertSame('approved', $this->statusOf($demoA));
    }

    public function test_cancelling_the_open_order_shows_it_cancelling_for_the_operator(): void
    {
        $demoB = $this->orderIdOf('DEMO_B');

        $this->screen()->call('openCancellation', $demoB)->call('cancel', $demoB)
            ->assertSet('cancellations', [])
            ->assertSeeHtmlInOrder(['<span class="status status-cancelling">Cancelling</span>', '<span class="note mt-1 block">Reason: operator</span>'])
            ->assertDontSeeHtml('wire:click="openCancellation(\''.$demoB.'\')"');

        $this->assertSame('cancelling', $this->statusOf($demoB));
    }

    public function test_cancelling_an_order_cancelled_in_another_tab_shows_that_nothing_changed(): void
    {
        $demoA = $this->orderIdOf('DEMO_A');
        $screen = $this->screen()->call('openCancellation', $demoA);

        $this->app->make(CommandBusInterface::class)->dispatch(new CancelOrderCommand($demoA, $this->operatorModel()->id));
        $screen->call('cancel', $demoA);

        $screen->assertSet('cancellations', [])
            ->assertSeeText(Orders::CANCELLATION_REFUSED)
            ->assertSeeHtml('role="alert"');
    }

    public function test_cancelling_an_order_after_its_signal_validity_ended_shows_that_it_can_no_longer_be_cancelled(): void
    {
        $demoA = $this->orderIdOf('DEMO_A');
        $screen = $this->screen()->call('openCancellation', $demoA);

        $this->travelTo(CarbonImmutable::parse('2026-11-10T16:00:00Z'));
        $screen->call('cancel', $demoA);

        $screen->assertSeeText(Orders::CANCELLATION_SIGNAL_VALIDITY_ENDED);
        $this->assertSame('approved', $this->statusOf($demoA));
    }

    public function test_cancelling_an_order_that_does_not_exist_shows_that_nothing_changed(): void
    {
        $this->screen()->call('openCancellation', 'not-an-order')->call('cancel', 'not-an-order')
            ->assertSeeText(Orders::UNKNOWN_ORDER);
    }

    /**
     * @return Testable<Component>
     */
    private function screen(): Testable
    {
        return Livewire::actingAs($this->operatorModel())->test(Orders::class);
    }

    private function statusOf(string $orderId): mixed
    {
        return DB::table('trading_orders')->where('id', $orderId)->value('status');
    }
}
