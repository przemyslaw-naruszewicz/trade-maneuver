<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Application\TradeSignal\Command\SetAsideTradeSignalMessage;

use DateTimeImmutable;
use TradeManeuver\Trading\Application\Audit\AuditContext;
use TradeManeuver\Trading\Application\Port\CommandInterface;
use TradeManeuver\Trading\Application\TradeSignal\Command\ReceiveTradeSignal\TradeSignalMessage;

/**
 * A delivered message that the intake cannot correlate or route, with the reason. The actor is its publisher, the
 * RabbitMQ user of the delivery, because the message has no checked source.
 *
 * @implements CommandInterface<null>
 */
final readonly class SetAsideTradeSignalMessageCommand implements CommandInterface
{
    public function __construct(
        public TradeSignalMessage $message,
        public ?string $publisherIdentity,
        public string $reason,
        public DateTimeImmutable $receivedAt,
    ) {}

    public function auditContext(): AuditContext
    {
        return new AuditContext('publisher:'.($this->publisherIdentity ?? ''));
    }

    /**
     * The message metadata with the publisher identity and the reason, for the audit trail and the log.
     *
     * @return array<string, string>
     */
    public function metadata(): array
    {
        return [
            ...$this->message->metadata(),
            'publisherIdentity' => $this->publisherIdentity ?? '',
            'reason' => $this->reason,
        ];
    }
}
