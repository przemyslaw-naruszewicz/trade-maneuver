<?php

declare(strict_types=1);

namespace Tests\Feature\Trading\Order;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Trading\Operator\Support\LivewireComponentRoots;
use Tests\Feature\Trading\Operator\Support\OperatorAccounts;
use Tests\Feature\Trading\Operator\Support\RenderedPanelPages;
use Tests\Feature\Trading\Operator\Support\RequestForgeryPreventedInTests;
use Tests\Feature\Trading\Order\Support\OrderDecisions;
use Tests\Feature\Trading\Order\Support\OrdersAwaitingApproval;
use Tests\TestCase;
use TradeManeuver\Trading\Infrastructure\Messaging\Jobs\RecordSignalOutcomeJob;

/**
 * The cancel action of the orders screen, sent as the browser sends it: as requests to the Livewire update endpoint
 * with the snapshot of the rendered screen. The order is approved, so its cancellation ends it with no broker call.
 */
final class OrderCancellationActionsTest extends TestCase
{
    use LivewireComponentRoots;
    use OperatorAccounts;
    use OrderDecisions;
    use OrdersAwaitingApproval;
    use RefreshDatabase;
    use RenderedPanelPages;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-11-09T11:00:00Z'));
        $this->createEnrolledOperator();
        $this->addTheInvestmentConfiguration();
        $this->addOrder('DEMO_A', '2026-11-10T16:00:00Z');
        $this->approveOrderOf('DEMO_A');
        DB::table('jobs')->delete();
    }

    public function test_the_cancel_action_cancels_the_order_as_the_logged_in_operator(): void
    {
        $orderId = $this->orderIdOf('DEMO_A');

        $opened = $this->snapshotAfter($this->sendActions($this->screenSnapshot(), [['openCancellation', $orderId]]));
        $this->sendActions($opened, [['cancel', $orderId]])->assertOk();

        $order = DB::table('trading_orders')->where('id', $orderId)->sole();
        $this->assertSame('cancelled', $order->status);
        $this->assertSame(0, $order->executed_quantity);
        $audit = DB::table('trading_audit_records')->where('entity_id', $orderId)->where('action', 'cancelled')->sole();
        $this->assertSame('operator:'.$this->operatorModel()->id, $audit->actor);
        $this->assertSame('2026-11-09 11:00:00+00', $audit->occurred_at);
        $job = json_decode((string) DB::table('jobs')->sole()->payload, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(RecordSignalOutcomeJob::class, $job['displayName']);
    }

    public function test_the_cancel_action_changes_nothing_without_an_open_confirmation(): void
    {
        $orderId = $this->orderIdOf('DEMO_A');

        $this->sendActions($this->screenSnapshot(), [['cancel', $orderId]])->assertOk();

        $this->assertSame('approved', DB::table('trading_orders')->where('id', $orderId)->value('status'));
    }

    public function test_the_cancel_action_refuses_a_request_without_an_authenticated_operator(): void
    {
        $orderId = $this->orderIdOf('DEMO_A');
        $snapshot = $this->screenSnapshot();
        $this->app->make('auth')->guard()->logout();

        $this->sendActions($snapshot, [['openCancellation', $orderId], ['cancel', $orderId]])->assertUnauthorized();

        $this->assertSame('approved', DB::table('trading_orders')->where('id', $orderId)->value('status'));
        $this->assertSame(0, DB::table('trading_audit_records')->where('entity_id', $orderId)->where('action', 'cancelled')->count());
    }

    public function test_the_cancel_action_refuses_a_request_without_the_session_csrf_token(): void
    {
        $orderId = $this->orderIdOf('DEMO_A');
        $snapshot = $this->screenSnapshot();
        $this->app->bind(PreventRequestForgery::class, RequestForgeryPreventedInTests::class);

        $this->sendActions($snapshot, [['openCancellation', $orderId], ['cancel', $orderId]], token: null)->assertStatus(419);
        $this->sendActions($snapshot, [['openCancellation', $orderId], ['cancel', $orderId]], token: 'not-the-session-token')->assertStatus(419);
        $this->assertSame('approved', DB::table('trading_orders')->where('id', $orderId)->value('status'));

        $this->sendActions($snapshot, [['openCancellation', $orderId], ['cancel', $orderId]])->assertOk();
        $this->assertSame('cancelled', DB::table('trading_orders')->where('id', $orderId)->value('status'));
    }

    private function screenSnapshot(): string
    {
        return (string) $this->componentRoot($this->panelPageAt('panel.orders'), 'trading.orders')->getAttribute('wire:snapshot');
    }

    /**
     * The snapshot an update response returns, which the browser sends with its next update.
     *
     * @param  TestResponse<Response>  $response
     */
    private function snapshotAfter(TestResponse $response): string
    {
        $response->assertOk();
        $snapshot = $response->json('components.0.snapshot');
        $this->assertIsString($snapshot);

        return $snapshot;
    }

    /**
     * Sends the action calls of one update request of the orders screen, with the session CSRF token unless another
     * token, or none, is given.
     *
     * @param  list<non-empty-list<mixed>>  $calls  each the method name, then its parameters
     * @return TestResponse<Response>
     */
    private function sendActions(string $snapshot, array $calls, ?string $token = ''): TestResponse
    {
        $payload = ['components' => [[
            'snapshot' => $snapshot,
            'updates' => [],
            'calls' => array_map(static fn (array $call): array => ['path' => '', 'method' => $call[0], 'params' => array_slice($call, 1)], $calls),
        ]]];
        if ($token !== null) {
            $payload['_token'] = $token === '' ? session()->token() : $token;
        }

        return $this->withHeaders(['X-Livewire' => '1'])->postJson(app('livewire')->getUpdateUri(), $payload);
    }
}
