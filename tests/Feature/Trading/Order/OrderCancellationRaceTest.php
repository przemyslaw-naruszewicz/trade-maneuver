<?php

declare(strict_types=1);

namespace Tests\Feature\Trading\Order;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Trading\Order\Support\OrderChangedConcurrentlyAfterLoad;
use Tests\TestCase;
use Tests\Unit\Trading\InvestmentConfiguration\Support\InvestmentConfigurationBuilder;
use Tests\Unit\Trading\Order\Support\OrderBuilder;
use Tests\Unit\Trading\TradeSignal\Support\TradeSignalBuilder;
use Throwable;
use TradeManeuver\Trading\Application\Order\Command\CancelOrder\CancelOrderCommand;
use TradeManeuver\Trading\Application\Order\Command\StartOrderSubmission\StartOrderSubmissionCommand;
use TradeManeuver\Trading\Application\Order\Exception\OrderCancellationRefusedException;
use TradeManeuver\Trading\Application\Port\CommandBusInterface;
use TradeManeuver\Trading\Application\Port\CommandInterface;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\Repository\InvestmentConfigurationRepositoryInterface;
use TradeManeuver\Trading\Domain\Order\Repository\Exception\OrderChangedConcurrentlyException;
use TradeManeuver\Trading\Domain\Order\Repository\OrderRepositoryInterface;
use TradeManeuver\Trading\Domain\Order\ValueObject\OrderId;
use TradeManeuver\Trading\Domain\TradeSignal\Repository\TradeSignalRepositoryInterface;

/**
 * The race between the operator cancelling an approved order and the start of its submission, against PostgreSQL. The
 * other operation runs in a separate process right after the first one loads the order and commits first; the
 * optimistic version check lets only one of the two succeed. Runs without a wrapping test transaction, so every write
 * is really committed or rolled back.
 */
final class OrderCancellationRaceTest extends TestCase
{
    use DatabaseTruncation;

    private const string OPERATOR_ID = '019a5a6e-0000-7000-8000-0000000000d1';

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-11-09T11:00:00Z'));
        $this->app->make(InvestmentConfigurationRepositoryInterface::class)->add(InvestmentConfigurationBuilder::anInvestmentConfiguration()->create());
        $this->app->make(TradeSignalRepositoryInterface::class)->add(TradeSignalBuilder::received(referencePrice: '10.00'));
        $this->app->make(OrderRepositoryInterface::class)->add(OrderBuilder::approved());
    }

    protected function tearDown(): void
    {
        DB::unprepared('TRUNCATE trading_orders, trading_trade_signal_evaluation_steps, trading_trade_signals, trading_investment_configurations, trading_outbox_messages, trading_audit_records, jobs');

        parent::tearDown();
    }

    public function test_when_the_submission_starts_first_the_cancellation_is_refused(): void
    {
        $this->changeTheOrderConcurrentlyAfterLoad('start-submission');

        $failure = $this->failureOf(new CancelOrderCommand(OrderBuilder::ID, self::OPERATOR_ID));

        $this->assertInstanceOf(OrderCancellationRefusedException::class, $failure, 'The cancellation was expected to lose to the start of the submission.');
        $this->assertInstanceOf(OrderChangedConcurrentlyException::class, $failure->getPrevious());
        $this->assertSame(0, DB::transactionLevel());
        $this->assertSame('submitting', DB::table('trading_orders')->where('id', OrderBuilder::ID)->value('status'));
        $this->assertSame(['submission_started'], $this->auditActions());
        $this->assertSame(0, DB::table('jobs')->count(), 'The refused cancellation was expected to queue nothing.');
    }

    public function test_when_the_cancellation_commits_first_the_submission_does_not_start(): void
    {
        $this->changeTheOrderConcurrentlyAfterLoad('cancel');

        $failure = $this->failureOf(new StartOrderSubmissionCommand(new OrderId(OrderBuilder::ID)));

        $this->assertInstanceOf(OrderChangedConcurrentlyException::class, $failure, 'The start of the submission was expected to lose to the cancellation.');
        $this->assertSame(0, DB::transactionLevel());
        $order = DB::table('trading_orders')->where('id', OrderBuilder::ID)->sole();
        $this->assertSame('cancelled', $order->status);
        $this->assertNull($order->submission_started_at);
        $this->assertSame(['cancelled'], $this->auditActions());
    }

    private function changeTheOrderConcurrentlyAfterLoad(string $operation): void
    {
        $this->app->extend(
            OrderRepositoryInterface::class,
            fn (OrderRepositoryInterface $orders): OrderRepositoryInterface => new OrderChangedConcurrentlyAfterLoad($orders, $operation, self::OPERATOR_ID),
        );
    }

    /**
     * @param  CommandInterface<mixed>  $command
     */
    private function failureOf(CommandInterface $command): ?Throwable
    {
        try {
            $this->app->make(CommandBusInterface::class)->dispatch($command);
        } catch (Throwable $failure) {
            return $failure;
        }

        return null;
    }

    /**
     * @return list<string> the actions of the order's audit records, in order
     */
    private function auditActions(): array
    {
        $actions = [];
        foreach (DB::table('trading_audit_records')->where('entity_type', 'order')->where('entity_id', OrderBuilder::ID)->orderBy('id')->pluck('action') as $action) {
            $actions[] = (string) $action;
        }

        return $actions;
    }
}
