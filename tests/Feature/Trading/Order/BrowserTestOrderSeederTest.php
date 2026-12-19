<?php

declare(strict_types=1);

namespace Tests\Feature\Trading\Order;

use Carbon\CarbonImmutable;
use Dom\HTMLDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
use Throwable;
use TradeManeuver\Trading\Application\Port\TradingSessionCalendarInterface;
use TradeManeuver\Trading\Domain\TradeSignal\ValueObject\Mic;
use TradeManeuver\Trading\Infrastructure\Broker\SimulatedBroker;
use TradeManeuver\Trading\Infrastructure\Operator\BrowserTestOperatorSeeder;
use TradeManeuver\Trading\Infrastructure\Operator\Eloquent\OperatorModel;
use TradeManeuver\Trading\Infrastructure\Order\BrowserTestOrderSeeder;
use TradeManeuver\Trading\Infrastructure\Order\ReadModel\OrderOverviewReadModel;

final class BrowserTestOrderSeederTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string|null> the simulated broker writes on a connection of its own */
    protected array $connectionsToTransact = [null, SimulatedBroker::CONNECTION];

    private const string SEEDED_AT = '2026-11-09T10:00:00Z';

    protected function setUp(): void
    {
        parent::setUp();

        config(['trading.analytics_applications' => [['id' => 'demo-analytics', 'rabbitmq_user' => 'demo-analytics']]]);
        $this->travelTo(CarbonImmutable::parse(self::SEEDED_AT));
        // bin/e2e seeds the browser-test operator account first, and the operator decides on the seeded orders.
        $this->seed(BrowserTestOperatorSeeder::class);
    }

    public function test_the_seeder_creates_the_investment_configuration_of_the_browser_tests(): void
    {
        $this->seed(BrowserTestOrderSeeder::class);

        $investmentConfiguration = DB::table('trading_investment_configurations')->where('reference', 'demo-eur')->first();
        $this->assertNotNull($investmentConfiguration, 'The investment configuration demo-eur was expected.');
        $this->assertDatabaseCount('trading_investment_configurations', 1);
        $this->assertSame('demo-eur', $investmentConfiguration->reference);
        $this->assertSame('EUR', $investmentConfiguration->currency);
        $this->assertSame('DEMO-ACC-001', $investmentConfiguration->brokerage_account);
        $this->assertSame('200.00', $investmentConfiguration->order_amount);
        $this->assertSame('0.50', $investmentConfiguration->limit_price_tolerance);
        $this->assertSame(['demo-analytics'], json_decode((string) $investmentConfiguration->authorized_analytics_applications, true, 512, JSON_THROW_ON_ERROR));
        $this->assertDatabaseHas('trading_audit_records', ['entity_id' => $investmentConfiguration->id, 'actor' => 'seeder:'.BrowserTestOrderSeeder::class]);
    }

    public function test_the_seeder_creates_the_three_orders_awaiting_approval_of_the_orders_mockup_from_long_trade_signals(): void
    {
        $this->seed(BrowserTestOrderSeeder::class);

        $orders = OrderOverviewReadModel::awaitingApproval()->get();
        $this->assertSame(['DEMO_A', 'DEMO_B', 'DEMO_C'], $orders->pluck('instrument_symbol')->all());
        $this->assertSame(['10.40', '6.20', '24.80'], $orders->pluck('reference_price_amount')->all());
        $this->assertSame(['10.45', '6.23', '24.92'], $orders->pluck('limit_price')->all());
        $this->assertSame([19, 32, 8], $orders->pluck('quantity')->all());
        foreach ($orders as $order) {
            $this->assertSame('DEMO', $order->instrument_mic);
            $this->assertSame('long', $order->direction);
            $this->assertSame('demo-analytics', $order->analytics_application);
            $this->assertSame('EUR', $order->reference_price_currency);
            $this->assertSame('200.00', $order->order_amount);
            $this->assertSame('2026-11-09 10:00:00+00', $order->reference_price_as_of);
            $this->assertGreaterThan(CarbonImmutable::parse(self::SEEDED_AT)->addHours(6), CarbonImmutable::parse($order->valid_until));
        }

        $demoA = $orders->firstOrFail('instrument_symbol', 'DEMO_A');
        $this->assertSame('0.72', $demoA->confidence);
        $this->assertSame(5, $demoA->horizon_sessions);
        $this->assertSame('2.00', $demoA->expected_move_min);
        $this->assertSame('4.00', $demoA->expected_move_max);
        $demoC = $orders->firstOrFail('instrument_symbol', 'DEMO_C');
        $this->assertSame('2026-11-30', $demoC->horizon_at);
        $this->assertNull($demoC->expected_move_min);
        $this->assertNull($demoC->expected_move_max);
    }

    public function test_the_seeder_creates_the_approved_and_the_refused_order_of_the_orders_mockup_as_the_operator(): void
    {
        $this->seed(BrowserTestOrderSeeder::class);

        $approved = OrderOverviewReadModel::otherNonTerminal()->where('status', 'approved')->sole();
        $this->assertSame('DEMO_A', $approved->instrument_symbol);
        $this->assertSame('approved', $approved->status);
        $this->assertSame('11.05', $approved->limit_price);
        $this->assertSame(18, $approved->quantity);
        $this->assertSame('none', $approved->execution_progress);
        $refused = OrderOverviewReadModel::terminal()->where('status', 'refused_by_operator')->sole();
        $this->assertSame('DEMO_C', $refused->instrument_symbol);
        $this->assertSame('refused_by_operator', $refused->status);
        $this->assertSame('23.99', $refused->reference_price_amount);
        $this->assertSame('24.10', $refused->limit_price);
        $this->assertSame(8, $refused->quantity);
        $this->assertSame('2026-11-09 10:00:00+00', $refused->ended_at);
        foreach ([$approved, $refused] as $order) {
            $this->assertSame('demo-analytics', $order->analytics_application);
            $this->assertSame('200.00', $order->order_amount);
        }
        $operator = 'operator:'.DB::table('trading_operators')->where('email', 'operator@example.test')->value('id');
        $this->assertDatabaseHas('trading_audit_records', ['entity_id' => $approved->id, 'action' => 'approved', 'actor' => $operator]);
        $this->assertDatabaseHas('trading_audit_records', ['entity_id' => $refused->id, 'action' => 'refused', 'actor' => $operator]);
        $this->assertSame(['SignalDeclined', 'RefusedByOperator'], array_values((array) DB::table('trading_trade_signals')->where('id', $refused->trade_signal_id)->first(['outcome', 'outcome_reason'])));
        $this->assertSame(['DEMO_A', 'DEMO_B', 'DEMO_C'], OrderOverviewReadModel::awaitingApproval()->pluck('instrument_symbol')->all());
    }

    public function test_the_seeder_creates_the_filled_order_of_the_orders_mockup_through_the_simulated_broker(): void
    {
        $this->seed(BrowserTestOrderSeeder::class);

        $filled = OrderOverviewReadModel::terminal()->where('status', 'filled')->sole();
        $this->assertSame('DEMO_A', $filled->instrument_symbol);
        $this->assertSame('filled', $filled->status);
        $this->assertSame('10.38', $filled->limit_price);
        $this->assertSame('EUR', $filled->currency);
        $this->assertSame(19, $filled->quantity);
        $this->assertSame('complete', $filled->execution_progress);
        $this->assertSame(19, $filled->executed_quantity);
        $this->assertSame('2026-11-09 10:00:00+00', $filled->ended_at);
        $this->assertSame('demo-analytics', $filled->analytics_application);
        $this->assertSame('200.00', $filled->order_amount);
        $this->assertSame(['OrderFilled', 19], array_values((array) DB::table('trading_trade_signals')->where('id', $filled->trade_signal_id)->first(['outcome', 'outcome_executed_quantity'])));
        $this->assertSame(['filled', '10.38'], array_values((array) DB::connection(SimulatedBroker::CONNECTION)->table('simulated_broker_orders')->where('client_order_id', 'tm-'.$filled->id)->first(['status', 'fill_price'])));
        $approved = OrderOverviewReadModel::otherNonTerminal()->where('status', 'approved')->sole();
        $this->assertSame(['DEMO_A', 'approved', '11.05'], [$approved->instrument_symbol, $approved->status, $approved->limit_price]);
    }

    public function test_the_seeder_creates_the_rejected_demo_d_order_and_the_partly_filled_demo_b_order_of_the_orders_mockup_through_the_simulated_broker(): void
    {
        $this->seed(BrowserTestOrderSeeder::class);

        $rejectedOrders = OrderOverviewReadModel::terminal()->where('status', 'rejected')->get();
        $this->assertCount(1, $rejectedOrders, 'One rejected order was expected.');
        $rejected = $rejectedOrders->firstOrFail();
        $this->assertSame('DEMO_D', $rejected->instrument_symbol);
        $this->assertSame('21.30', $rejected->limit_price);
        $this->assertSame('EUR', $rejected->currency);
        $this->assertSame(9, $rejected->quantity);
        $this->assertSame('none', $rejected->execution_progress);
        $this->assertSame(0, $rejected->executed_quantity);
        $this->assertSame('2026-11-09 10:00:00+00', $rejected->ended_at);
        $this->assertSame(['OrderRejected', null], array_values((array) DB::table('trading_trade_signals')->where('id', $rejected->trade_signal_id)->first(['outcome', 'outcome_executed_quantity'])));
        $openOrders = OrderOverviewReadModel::otherNonTerminal()->where('status', 'open')->where('instrument_symbol', 'DEMO_B')->get();
        $this->assertCount(1, $openOrders, 'One open DEMO_B order was expected.');
        $partlyFilled = $openOrders->firstOrFail();
        $this->assertSame('DEMO_B', $partlyFilled->instrument_symbol);
        $this->assertSame('7.12', $partlyFilled->limit_price);
        $this->assertSame('EUR', $partlyFilled->currency);
        $this->assertSame(28, $partlyFilled->quantity);
        $this->assertSame('partial', $partlyFilled->execution_progress);
        $this->assertSame(12, $partlyFilled->executed_quantity);
        $this->assertNull($partlyFilled->ended_at);
        $this->assertNull(DB::table('trading_trade_signals')->where('id', $partlyFilled->trade_signal_id)->value('outcome'));
        foreach ([$rejected, $partlyFilled] as $order) {
            $this->assertSame('demo-analytics', $order->analytics_application);
            $this->assertSame('200.00', $order->order_amount);
        }
        $simulatedOrders = DB::connection(SimulatedBroker::CONNECTION)->table('simulated_broker_orders');
        $this->assertSame(['rejected', 0], array_values((array) (clone $simulatedOrders)->where('client_order_id', 'tm-'.$rejected->id)->first(['status', 'executed_quantity'])));
        $this->assertSame(['open', 12, '7.12'], array_values((array) (clone $simulatedOrders)->where('client_order_id', 'tm-'.$partlyFilled->id)->first(['status', 'executed_quantity', 'fill_price'])));
    }

    public function test_without_an_open_trading_session_the_approved_demo_a_order_waits_and_the_submitted_orders_keep_their_statuses(): void
    {
        // As in the e2e environment, DEMO has no trading days, so no trading session is open.
        config(['trading.trading_session_calendar.exchanges.DEMO.trading_days' => []]);

        $failure = null;
        try {
            $this->seed(BrowserTestOrderSeeder::class);
        } catch (Throwable $exception) {
            $failure = $exception;
        }

        $this->assertNull($failure, sprintf('The seeder was expected to submit the orders it seeds through an open calendar of its own, and it failed: %s', $failure?->getMessage()));
        $approved = OrderOverviewReadModel::otherNonTerminal()->where('status', 'approved')->sole();
        $this->assertSame(['DEMO_A', '11.05', 'none'], [$approved->instrument_symbol, $approved->limit_price, $approved->execution_progress]);
        $this->assertFalse($this->app->make(TradingSessionCalendarInterface::class)->isOpen(new Mic('DEMO'), CarbonImmutable::now()), 'The seeder was expected to leave the configured calendar in place.');
        $this->assertSame(
            ['approved DEMO_A', 'cancelled DEMO_E', 'cancelling DEMO_E', 'expired DEMO_B', 'filled DEMO_A', 'lapsed DEMO_A', 'open DEMO_B', 'open DEMO_C', 'rejected DEMO_D', 'submitting DEMO_F'],
            OrderOverviewReadModel::query()->whereNotIn('status', ['awaiting_approval', 'refused_by_operator'])->orderBy('status')->orderBy('instrument_symbol')->get()
                ->map(fn (OrderOverviewReadModel $order): string => $order->status.' '.$order->instrument_symbol)->all(),
        );
        $this->assertSame(12, OrderOverviewReadModel::otherNonTerminal()->where('status', 'open')->where('instrument_symbol', 'DEMO_B')->sole()->executed_quantity);

        $operator = OperatorModel::query()->where('email', BrowserTestOperatorSeeder::EMAIL)->firstOrFail();
        // The committed test build, so that the page renders without a local frontend build or a Vite dev server.
        $this->app->usePublicPath(base_path('tests/Fixtures/vite-build'));
        $screen = HTMLDocument::createFromString((string) $this->actingAs($operator)->get(route('panel.orders'))->assertOk()->getContent(), LIBXML_NOERROR);
        $statuses = [];
        foreach ($screen->querySelectorAll('#non-terminal-orders + * tbody td:nth-child(2)') as $cell) {
            $statuses[] = [$cell->querySelector('.status')?->textContent, $cell->querySelector('.note')?->textContent];
        }
        $this->assertSame([['Submitting', 'Since 10:00:00 UTC'], ['Open', null], ['Cancelling', 'Reason: operator'], ['Open', null], ['Approved', 'Waiting for a trading session']], $statuses);
    }

    public function test_the_seeder_creates_the_expired_demo_b_order_the_lapsed_demo_a_order_and_the_open_demo_c_order_of_the_orders_mockup(): void
    {
        $this->seed(BrowserTestOrderSeeder::class);

        $expiredOrders = OrderOverviewReadModel::terminal()->where('status', 'expired')->get();
        $this->assertCount(1, $expiredOrders, 'One expired order was expected.');
        $expired = $expiredOrders->firstOrFail();
        $this->assertSame(['DEMO_B', '6.60', 30, 'partial', 16], [$expired->instrument_symbol, $expired->limit_price, $expired->quantity, $expired->execution_progress, $expired->executed_quantity]);
        $this->assertSame(['OrderExpired', 16], array_values((array) DB::table('trading_trade_signals')->where('id', $expired->trade_signal_id)->first(['outcome', 'outcome_executed_quantity'])));
        $this->assertSame('end_of_signal_validity', DB::table('trading_orders')->where('id', $expired->id)->value('cancellation_reason'));
        $this->assertSame(['cancelled', 16], array_values((array) DB::connection(SimulatedBroker::CONNECTION)->table('simulated_broker_orders')->where('client_order_id', 'tm-'.$expired->id)->first(['status', 'executed_quantity'])));
        $lapsed = OrderOverviewReadModel::terminal()->where('status', 'lapsed')->sole();
        $this->assertSame(['DEMO_A', '10.30', 19, 'none', 0], [$lapsed->instrument_symbol, $lapsed->limit_price, $lapsed->quantity, $lapsed->execution_progress, $lapsed->executed_quantity]);
        $this->assertSame(['SignalDeclined', 'SignalExpired'], array_values((array) DB::table('trading_trade_signals')->where('id', $lapsed->trade_signal_id)->first(['outcome', 'outcome_reason'])));
        $open = OrderOverviewReadModel::otherNonTerminal()->where('status', 'open')->where('instrument_symbol', 'DEMO_C')->sole();
        $this->assertSame(['27.40', 7, 'none', 0], [$open->limit_price, $open->quantity, $open->execution_progress, $open->executed_quantity]);
        $this->assertGreaterThan(CarbonImmutable::parse(self::SEEDED_AT)->addDay(), CarbonImmutable::parse($open->valid_until));
        $this->assertSame(['open', 0], array_values((array) DB::connection(SimulatedBroker::CONNECTION)->table('simulated_broker_orders')->where('client_order_id', 'tm-'.$open->id)->first(['status', 'executed_quantity'])));
        foreach ([$expired, $lapsed, $open] as $order) {
            $this->assertSame('demo-analytics', $order->analytics_application);
            $this->assertSame('200.00', $order->order_amount);
        }
        $this->assertSame(['DEMO_F', 'DEMO_B', 'DEMO_E', 'DEMO_C', 'DEMO_A'], OrderOverviewReadModel::otherNonTerminal()->pluck('instrument_symbol')->all(), 'The non-terminal orders were expected in the order of the mockup.');
    }

    public function test_the_seeder_creates_the_demo_e_order_the_operator_cancels_while_open_and_the_one_the_simulated_broker_cancels_on_its_own(): void
    {
        $this->seed(BrowserTestOrderSeeder::class);

        $cancellingOrders = OrderOverviewReadModel::otherNonTerminal()->where('status', 'cancelling')->get();
        $this->assertCount(1, $cancellingOrders, 'One cancelling order was expected.');
        $cancelling = $cancellingOrders->firstOrFail();
        $this->assertSame(
            ['DEMO_E', 'DEMO', '14.05', 'EUR', 14, 'partial', 5, 'operator', null],
            [$cancelling->instrument_symbol, $cancelling->instrument_mic, $cancelling->limit_price, $cancelling->currency, $cancelling->quantity, $cancelling->execution_progress, $cancelling->executed_quantity, $cancelling->cancellation_reason, $cancelling->ended_at],
        );
        $this->assertNull(DB::table('trading_trade_signals')->where('id', $cancelling->trade_signal_id)->value('outcome'));
        $this->assertSame(['open', 5], array_values((array) DB::connection(SimulatedBroker::CONNECTION)->table('simulated_broker_orders')->where('client_order_id', 'tm-'.$cancelling->id)->first(['status', 'executed_quantity'])), 'No step of the simulated broker was expected to reach the order after the operator cancelled it.');
        $this->assertSame(1, DB::table('jobs')->where('payload', 'like', '%RequestOrderCancellationJob%')->count(), 'The cancellation request was expected to stay queued, as no queue worker runs in the e2e environment.');

        $cancelledOrders = OrderOverviewReadModel::terminal()->where('status', 'cancelled')->get();
        $this->assertCount(1, $cancelledOrders, 'One cancelled order was expected.');
        $cancelled = $cancelledOrders->firstOrFail();
        $this->assertSame(
            ['DEMO_E', 'DEMO', '14.20', 'EUR', 14, 'partial', 5, null],
            [$cancelled->instrument_symbol, $cancelled->instrument_mic, $cancelled->limit_price, $cancelled->currency, $cancelled->quantity, $cancelled->execution_progress, $cancelled->executed_quantity, $cancelled->cancellation_reason],
        );
        $this->assertSame(['OrderCancelled', 5], array_values((array) DB::table('trading_trade_signals')->where('id', $cancelled->trade_signal_id)->first(['outcome', 'outcome_executed_quantity'])));
        $this->assertSame(['cancelled', 5], array_values((array) DB::connection(SimulatedBroker::CONNECTION)->table('simulated_broker_orders')->where('client_order_id', 'tm-'.$cancelled->id)->first(['status', 'executed_quantity'])));
        foreach ([$cancelling, $cancelled] as $order) {
            $this->assertSame(['demo-analytics', '200.00'], [$order->analytics_application, $order->order_amount]);
        }
    }

    public function test_the_seeder_creates_the_submitting_demo_f_order_of_the_orders_mockup_whose_submission_response_the_simulated_broker_lost(): void
    {
        $this->seed(BrowserTestOrderSeeder::class);

        $submitting = OrderOverviewReadModel::otherNonTerminal()->where('status', 'submitting')->sole();
        $this->assertSame(
            ['DEMO_F', 'DEMO', '16.58', 'EUR', 12, 'none', 0, null],
            [$submitting->instrument_symbol, $submitting->instrument_mic, $submitting->limit_price, $submitting->currency, $submitting->quantity, $submitting->execution_progress, $submitting->executed_quantity, $submitting->ended_at],
        );
        $this->assertSame('2026-11-09 10:00:00+00', $submitting->submission_started_at);
        $this->assertSame(['demo-analytics', '200.00'], [$submitting->analytics_application, $submitting->order_amount]);
        $this->assertNull(DB::table('trading_orders')->where('id', $submitting->id)->value('broker_order_id'));
        $this->assertNull(DB::table('trading_trade_signals')->where('id', $submitting->trade_signal_id)->value('outcome'));
        $this->assertSame(['open', 0], array_values((array) DB::connection(SimulatedBroker::CONNECTION)->table('simulated_broker_orders')->where('client_order_id', 'tm-'.$submitting->id)->first(['status', 'executed_quantity'])));
    }
}
