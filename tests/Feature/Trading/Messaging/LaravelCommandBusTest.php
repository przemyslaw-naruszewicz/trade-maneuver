<?php

declare(strict_types=1);

namespace Tests\Feature\Trading\Messaging;

use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use LogicException;
use RuntimeException;
use Tests\Feature\Trading\Messaging\Support\RecordTestAuditCommand;
use Tests\Feature\Trading\Messaging\Support\RecordTestAuditCommandHandler;
use Tests\Feature\Trading\Messaging\Support\RecordTransactionLevelJob;
use Tests\Feature\Trading\Messaging\Support\TransactionLevelRecordingHandler;
use Tests\Feature\Trading\Messaging\Support\TransactionLevels;
use Tests\TestCase;
use TradeManeuver\Trading\Application\Operator\Command\ConfirmOperatorTotpCode\ConfirmOperatorTotpCodeCommand;
use TradeManeuver\Trading\Application\Operator\Command\ConfirmOperatorTotpCode\ConfirmOperatorTotpCodeCommandHandler;
use TradeManeuver\Trading\Application\Order\Command\ApproveOrder\ApproveOrderCommand;
use TradeManeuver\Trading\Application\Port\CommandBusInterface;
use TradeManeuver\Trading\Application\Port\DomainEventBusInterface;
use TradeManeuver\Trading\Application\Port\TransactionManagerInterface;
use TradeManeuver\Trading\Infrastructure\Messaging\CommandTransactionMiddleware;
use TradeManeuver\Trading\Infrastructure\Messaging\InMemoryDomainEventRecorder;
use TradeManeuver\Trading\Infrastructure\Messaging\LaravelCommandBus;

/**
 * Runs without a wrapping test transaction, so every write a command makes is really committed or rolled back.
 */
final class LaravelCommandBusTest extends TestCase
{
    use DatabaseTruncation;

    private LaravelCommandBus $bus;

    protected function setUp(): void
    {
        parent::setUp();

        $this->bus = new LaravelCommandBus(
            $this->app,
            [RecordTestAuditCommand::class => RecordTestAuditCommandHandler::class],
            new CommandTransactionMiddleware(
                $this->app->make(TransactionManagerInterface::class),
                new InMemoryDomainEventRecorder,
                $this->app->make(DomainEventBusInterface::class),
            ),
        );
        $this->app->instance(CommandBusInterface::class, $this->bus);
    }

    protected function tearDown(): void
    {
        DB::unprepared('TRUNCATE trading_audit_records');

        parent::tearDown();
    }

    public function test_the_handlers_result_reaches_the_caller(): void
    {
        $result = $this->bus->dispatch(new RecordTestAuditCommand('first'));

        $this->assertSame('recorded first', $result);
    }

    public function test_a_commands_changes_commit(): void
    {
        $this->bus->dispatch(new RecordTestAuditCommand('first'));

        $this->assertSame(0, DB::transactionLevel());
        $this->assertSame(['first'], $this->recordedEntities());
    }

    public function test_a_handler_that_throws_leaves_no_change_and_the_exception_reaches_the_caller(): void
    {
        try {
            $this->bus->dispatch(new RecordTestAuditCommand('failed', fail: true));
            $this->fail('The handler\'s exception reaches the caller.');
        } catch (RuntimeException $exception) {
            $this->assertSame('The test command fails after its audit record.', $exception->getMessage());
        }

        $this->assertSame(0, DB::transactionLevel());
        $this->assertSame([], $this->recordedEntities());
    }

    public function test_a_command_sent_from_a_running_command_is_refused_and_neither_command_leaves_a_change(): void
    {
        try {
            $this->bus->dispatch(new RecordTestAuditCommand('outer', next: new RecordTestAuditCommand('inner')));
            $this->fail('The command sent from a running command is refused.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('another command is still running', $exception->getMessage());
        }

        $this->assertSame(0, DB::transactionLevel());
        $this->assertSame([], $this->recordedEntities());
    }

    public function test_after_a_failed_command_the_next_command_runs_and_commits(): void
    {
        try {
            $this->bus->dispatch(new RecordTestAuditCommand('failed', fail: true));
        } catch (RuntimeException) {
            // The failure itself is another test's subject.
        }

        $this->assertDoesntThrow(fn () => $this->bus->dispatch(new RecordTestAuditCommand('next')));
        $this->assertSame(0, DB::transactionLevel());
        $this->assertSame(['next'], $this->recordedEntities());
    }

    public function test_after_a_refused_command_the_next_command_runs_and_commits(): void
    {
        try {
            $this->bus->dispatch(new RecordTestAuditCommand('outer', next: new RecordTestAuditCommand('inner')));
        } catch (LogicException) {
            // The refusal itself is another test's subject.
        }

        $this->assertDoesntThrow(fn () => $this->bus->dispatch(new RecordTestAuditCommand('next')));
        $this->assertSame(0, DB::transactionLevel());
        $this->assertSame(['next'], $this->recordedEntities());
    }

    public function test_the_applications_own_dispatcher_has_no_handler_for_a_trading_command_and_runs_a_job_outside_any_transaction(): void
    {
        $dispatcher = $this->app->make(Dispatcher::class);
        $levels = new TransactionLevels;
        $this->app->instance(TransactionLevels::class, $levels);

        $dispatcher->dispatchSync(new RecordTransactionLevelJob);

        $this->assertFalse($dispatcher->hasCommandHandler(new ApproveOrderCommand('019a5a6e-0000-7000-8000-0000000000a1', '019a5a6e-0000-7000-8000-0000000000d1')));
        $this->assertSame([0], $levels->seen);
    }

    public function test_the_trading_command_bus_runs_a_trading_command_through_its_handler_in_a_transaction(): void
    {
        $this->app->forgetInstance(CommandBusInterface::class);
        $levels = new TransactionLevels;
        $this->app->instance(TransactionLevels::class, $levels);
        $this->app->bind(ConfirmOperatorTotpCodeCommandHandler::class, TransactionLevelRecordingHandler::class);

        $this->app->make(CommandBusInterface::class)->dispatch(new ConfirmOperatorTotpCodeCommand('019a5a6e-0000-7000-8000-0000000000d1', '123456'));

        $this->assertSame([1], $levels->seen);
    }

    /**
     * @return array<mixed>
     */
    private function recordedEntities(): array
    {
        return DB::table('trading_audit_records')->orderBy('id')->pluck('entity_id')->all();
    }
}
