<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Application\TradeSignal\Command\SetAsideTradeSignalMessage;

use TradeManeuver\Trading\Application\Audit\AuditRecordDto;
use TradeManeuver\Trading\Application\Port\AuditTrailInterface;

/**
 * Audits a message set aside at intake. No aggregate records this inbox fact as a domain event, so the handler
 * writes the audit record itself.
 */
final readonly class SetAsideTradeSignalMessageCommandHandler
{
    private const string ENTITY_TYPE = 'trade_signal';

    public function __construct(private AuditTrailInterface $auditTrail) {}

    public function handle(SetAsideTradeSignalMessageCommand $command): void
    {
        $metadata = $command->metadata();
        $this->auditTrail->record(new AuditRecordDto(
            $command->auditContext()->actor,
            $command->receivedAt,
            self::ENTITY_TYPE,
            $metadata['id'],
            'set_aside',
            $metadata,
        ));
    }
}
