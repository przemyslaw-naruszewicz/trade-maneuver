<?php

declare(strict_types=1);

namespace Tests\Feature\Trading\Order;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Trading\Operator\Support\OperatorAccounts;
use Tests\Feature\Trading\Order\Support\OrderDecisions;
use Tests\Feature\Trading\Order\Support\OrdersAwaitingApproval;
use Tests\Support\Trading\DeterministicBrokerGateway;
use Tests\TestCase;
use TradeManeuver\Trading\Application\Port\BrokerGatewayInterface;
use TradeManeuver\Trading\Infrastructure\Messaging\Jobs\SubmitOrderJob;

/**
 * The submission of an approved order and the fills the broker reports, against PostgreSQL, with the deterministic
 * broker gateway in place of the broker. The order of the trade signal with the reference price 51.00 EUR has the
 * limit price 52.02 EUR and the quantity 19 under the settings 1000.00 EUR and 2 %.
 */
final class OrderSubmissionTest extends TestCase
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
        $this->brokerGateway->fillCompletely('DEMO_A');
        $this->app->instance(BrokerGatewayInterface::class, $this->brokerGateway);
        $this->createEnrolledOperator();
        $this->addTheInvestmentConfiguration();
        $this->addOrder('DEMO_A', '2026-11-10T16:00:00Z', '51.00');
    }

    public function test_approving_an_order_queues_its_submission(): void
    {
        $orderId = $this->orderIdOf('DEMO_A');

        $this->approveOrderOf('DEMO_A');

        $jobs = DB::table('jobs')->pluck('payload');
        $this->assertCount(1, $jobs, 'The approval was expected to queue one job.');
        $job = json_decode((string) $jobs[0], true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(SubmitOrderJob::class, $job['displayName']);
        $this->assertStringContainsString($orderId, $job['data']['command']);
        $this->assertSame('approved', DB::table('trading_orders')->value('status'));
        $this->assertSame([], $this->brokerGateway->submissions());
    }
}
