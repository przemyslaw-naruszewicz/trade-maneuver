<?php

declare(strict_types=1);

namespace Tests\Feature\Trading\Order;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\Feature\Trading\Order\Support\FailingOrderApprovedHandler;
use Tests\Feature\Trading\Order\Support\OrderRefusedConcurrentlyAfterLoad;
use Tests\TestCase;
use Tests\Unit\Trading\InvestmentConfiguration\Support\InvestmentConfigurationBuilder;
use Tests\Unit\Trading\Order\Support\OrderBuilder;
use Tests\Unit\Trading\TradeSignal\Support\TradeSignalBuilder;
use TradeManeuver\Trading\Application\Order\Command\ApproveOrder\ApproveOrderCommand;
use TradeManeuver\Trading\Application\Order\Command\RefuseOrder\RefuseOrderCommand;
use TradeManeuver\Trading\Application\Order\Exception\OrderAlreadyDecidedException;
use TradeManeuver\Trading\Application\Port\CommandBusInterface;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\Repository\InvestmentConfigurationRepositoryInterface;
use TradeManeuver\Trading\Domain\Order\Event\OrderApproved;
use TradeManeuver\Trading\Domain\Order\Repository\OrderRepositoryInterface;
use TradeManeuver\Trading\Domain\TradeSignal\Repository\TradeSignalRepositoryInterface;
use TradeManeuver\Trading\Infrastructure\Messaging\LaravelDomainEventBus;

/**
 * The command bus dispatches the domain events that the approval records, in the approval's transaction. Runs without
 * a wrapping test transaction, so every write is really committed or rolled back. The setup writes no audit record.
 */
final class ApproveOrderDomainEventDispatchTest extends TestCase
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

    public function test_approving_an_order_writes_exactly_one_audit_record(): void
    {
        $this->app->make(CommandBusInterface::class)->dispatch(new ApproveOrderCommand(OrderBuilder::ID, self::OPERATOR_ID, '10.50'));

        $this->assertSame('approved', DB::table('trading_orders')->where('id', OrderBuilder::ID)->value('status'));
        $this->assertSame([['order', OrderBuilder::ID, 'approved', 'operator:'.self::OPERATOR_ID]], $this->auditRecords());
    }

    public function test_an_approval_that_loses_a_version_conflict_to_a_concurrent_refusal_writes_no_audit_record(): void
    {
        $this->app->extend(
            OrderRepositoryInterface::class,
            fn (OrderRepositoryInterface $orders): OrderRepositoryInterface => new OrderRefusedConcurrentlyAfterLoad($orders, self::OPERATOR_ID),
        );

        $failure = null;
        try {
            $this->app->make(CommandBusInterface::class)->dispatch(new ApproveOrderCommand(OrderBuilder::ID, self::OPERATOR_ID));
        } catch (OrderAlreadyDecidedException $caught) {
            $failure = $caught;
        }

        $this->assertNotNull($failure, 'The approval was expected to lose to the refusal.');
        $this->assertSame(0, DB::transactionLevel());
        $this->assertSame('refused_by_operator', DB::table('trading_orders')->where('id', OrderBuilder::ID)->value('status'));
        $this->assertSame([['order', OrderBuilder::ID, 'refused', 'operator:'.self::OPERATOR_ID]], $this->auditRecords());
    }

    public function test_a_failing_domain_event_handler_rolls_back_the_approval_and_its_audit_record(): void
    {
        $this->app->make(LaravelDomainEventBus::class)->listen(OrderApproved::class, FailingOrderApprovedHandler::class);

        $failure = $this->failingApproval();

        $this->assertSame(FailingOrderApprovedHandler::MESSAGE, $failure?->getMessage());
        $this->assertSame(0, DB::transactionLevel());
        $this->assertSame('awaiting_approval', DB::table('trading_orders')->where('id', OrderBuilder::ID)->value('status'));
        $this->assertSame([], $this->auditRecords());
    }

    public function test_the_next_command_after_a_failed_approval_dispatches_only_its_own_events(): void
    {
        $this->app->make(LaravelDomainEventBus::class)->listen(OrderApproved::class, FailingOrderApprovedHandler::class);
        $this->failingApproval();

        $this->app->make(CommandBusInterface::class)->dispatch(new RefuseOrderCommand(OrderBuilder::ID, self::OPERATOR_ID, 'Refused after the failed approval.'));

        $this->assertSame('refused_by_operator', DB::table('trading_orders')->where('id', OrderBuilder::ID)->value('status'));
        $this->assertSame([['order', OrderBuilder::ID, 'refused', 'operator:'.self::OPERATOR_ID]], $this->auditRecords());
    }

    private function failingApproval(): ?RuntimeException
    {
        try {
            $this->app->make(CommandBusInterface::class)->dispatch(new ApproveOrderCommand(OrderBuilder::ID, self::OPERATOR_ID));
        } catch (RuntimeException $caught) {
            return $caught;
        }

        return null;
    }

    /**
     * @return list<array{string, string, string, string}>
     */
    private function auditRecords(): array
    {
        $records = [];
        foreach (DB::table('trading_audit_records')->orderBy('id')->get() as $record) {
            $records[] = [(string) $record->entity_type, (string) $record->entity_id, (string) $record->action, (string) $record->actor];
        }

        return $records;
    }
}
