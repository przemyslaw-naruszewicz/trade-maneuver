<?php

declare(strict_types=1);

namespace Tests\Feature\Trading\Messaging\Support;

use DateTimeImmutable;
use RuntimeException;
use TradeManeuver\Trading\Application\Audit\AuditRecordDto;
use TradeManeuver\Trading\Application\Port\AuditTrailInterface;
use TradeManeuver\Trading\Application\Port\CommandBusInterface;

final readonly class RecordTestAuditCommandHandler
{
    public function __construct(
        private AuditTrailInterface $auditTrail,
        private CommandBusInterface $commandBus,
    ) {}

    public function handle(RecordTestAuditCommand $command): string
    {
        $this->auditTrail->record(new AuditRecordDto(
            $command->auditContext()->actor,
            new DateTimeImmutable,
            'test_entity',
            $command->entityId,
            'recorded',
            [],
        ));
        if ($command->fail) {
            throw new RuntimeException('The test command fails after its audit record.');
        }
        if ($command->next !== null) {
            $this->commandBus->dispatch($command->next);
        }

        return 'recorded '.$command->entityId;
    }
}
