<?php

declare(strict_types=1);

namespace Tests\Feature\Trading\Order;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\Feature\Trading\Order\Support\FailingOrderApprovedHandler;
use Tests\Feature\Trading\Order\Support\OrderRefusedAfterLoad;
use Tests\TestCase;
use Tests\Unit\Trading\InvestmentConfiguration\Support\InvestmentConfigurationBuilder;
use Tests\Unit\Trading\Order\Support\OrderBuilder;
use Tests\Unit\Trading\TradeSignal\Support\TradeSignalBuilder;
use TradeManeuver\Trading\Application\Order\Command\ApproveOrder\ApproveOrderCommand;
use TradeManeuver\Trading\Application\Order\Command\ApproveOrder\ApproveOrderCommandHandler;
use TradeManeuver\Trading\Application\Order\Exception\OrderAlreadyDecidedException;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\Repository\InvestmentConfigurationRepositoryInterface;
use TradeManeuver\Trading\Domain\Order\Event\OrderApproved;
use TradeManeuver\Trading\Domain\Order\Repository\OrderRepositoryInterface;
use TradeManeuver\Trading\Domain\TradeSignal\Repository\TradeSignalRepositoryInterface;
use TradeManeuver\Trading\Infrastructure\Messaging\LaravelDomainEventBus;

/**
 * The audit record of an approval, which its domain event handler writes in the approval's transaction. Runs without
 * a wrapping test transaction, so every write the approval makes is really committed or rolled back.
 */
final class ApproveOrderAtomicityTest extends TestCase
{
    use DatabaseTruncation;

    private const string OPERATOR_ID = '019a5a6e-0000-7000-8000-0000000000d1';

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-11-09T11:00:00Z'));
        $this->app->make(InvestmentConfigurationRepositoryInterface::class)->add(InvestmentConfigurationBuilder::anInvestmentConfiguration()->create());
        $this->app->make(TradeSignalRepositoryInterface::class)->add(TradeSignalBuilder::received(referencePrice: '10.00'));
        $this->app->make(OrderRepositoryInterface::class)->add(OrderBuilder::awaitingApproval());
    }

    protected function tearDown(): void
    {
        DB::unprepared('TRUNCATE trading_orders, trading_trade_signal_evaluation_steps, trading_trade_signals, trading_investment_configurations, trading_outbox_messages, trading_audit_records, jobs');

        parent::tearDown();
    }

    public function test_an_approval_writes_exactly_one_audit_record(): void
    {
        $this->approve();

        $this->assertSame('approved', DB::table('trading_orders')->where('id', OrderBuilder::ID)->value('status'));
        $this->assertSame(['approved'], $this->auditedDecisions());
    }

    public function test_an_approval_that_loses_a_version_conflict_to_a_concurrent_refusal_writes_no_audit_record(): void
    {
        $this->app->extend(OrderRepositoryInterface::class, fn (OrderRepositoryInterface $orders): OrderRepositoryInterface => new OrderRefusedAfterLoad($orders, self::OPERATOR_ID));

        $failure = null;
        try {
            $this->approve();
        } catch (OrderAlreadyDecidedException $caught) {
            $failure = $caught;
        }

        $this->assertInstanceOf(OrderAlreadyDecidedException::class, $failure);
        $this->assertSame('refused_by_operator', DB::table('trading_orders')->where('id', OrderBuilder::ID)->value('status'));
        $this->assertSame(['refused'], $this->auditedDecisions());
    }

    public function test_a_failing_domain_event_handler_rolls_back_the_approval_and_its_audit_record(): void
    {
        $this->app->make(LaravelDomainEventBus::class)->listen(OrderApproved::class, FailingOrderApprovedHandler::class);

        $failure = null;
        try {
            $this->approve();
        } catch (RuntimeException $caught) {
            $failure = $caught;
        }

        $this->assertSame(FailingOrderApprovedHandler::MESSAGE, $failure?->getMessage());
        $this->assertSame(0, DB::transactionLevel());
        $order = DB::table('trading_orders')->where('id', OrderBuilder::ID)->sole();
        $this->assertSame('awaiting_approval', $order->status);
        $this->assertSame('10.20', $order->limit_price);
        $this->assertSame(1, $order->version);
        $this->assertSame([], $this->auditedDecisions());
    }

    private function approve(): void
    {
        $this->app->make(ApproveOrderCommandHandler::class)->handle(new ApproveOrderCommand(OrderBuilder::ID, self::OPERATOR_ID, '10.50'));
    }

    /**
     * The actions of the order's audit records other than its creation.
     *
     * @return array<int, mixed>
     */
    private function auditedDecisions(): array
    {
        return DB::table('trading_audit_records')->where('entity_id', OrderBuilder::ID)->where('action', '!=', 'created')->orderBy('id')->pluck('action')->all();
    }
}
