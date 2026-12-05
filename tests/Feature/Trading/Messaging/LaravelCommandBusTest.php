<?php

declare(strict_types=1);

namespace Tests\Feature\Trading\Messaging;

use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Trading\Messaging\Support\RecordTestAuditCommand;
use Tests\Feature\Trading\Messaging\Support\RecordTestAuditCommandHandler;
use Tests\TestCase;
use TradeManeuver\Trading\Application\Port\CommandBusInterface;
use TradeManeuver\Trading\Application\Port\TransactionManagerInterface;
use TradeManeuver\Trading\Infrastructure\Messaging\CommandTransactionMiddleware;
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
            new CommandTransactionMiddleware($this->app->make(TransactionManagerInterface::class)),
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

    /**
     * @return list<string>
     */
    private function recordedEntities(): array
    {
        return DB::table('trading_audit_records')->orderBy('id')->pluck('entity_id')->all();
    }
}
