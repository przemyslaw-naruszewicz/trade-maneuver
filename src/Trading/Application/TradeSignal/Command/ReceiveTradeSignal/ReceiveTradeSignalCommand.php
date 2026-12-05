<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Application\TradeSignal\Command\ReceiveTradeSignal;

use DateTimeImmutable;
use TradeManeuver\Trading\Application\Audit\AuditContext;
use TradeManeuver\Trading\Application\Inbox\InboxDelivery;
use TradeManeuver\Trading\Application\Port\CommandInterface;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\ValueObject\AnalyticsApplicationId;
use TradeManeuver\Trading\Domain\TradeSignal\ValueObject\TradeSignalId;

/**
 * A checked `tm.trade-signal.v1` message: its trade signal id, its source, which is a known analytics application that
 * published it under its registered identity, the message, and the time it was received. The source is the actor,
 * and the message metadata are the audit values of the events.
 *
 * @implements CommandInterface<InboxDelivery>
 */
final readonly class ReceiveTradeSignalCommand implements CommandInterface
{
    public function __construct(
        public TradeSignalId $id,
        public AnalyticsApplicationId $source,
        public TradeSignalMessage $message,
        public DateTimeImmutable $receivedAt,
    ) {}

    public function auditContext(): AuditContext
    {
        return AuditContext::ofAnalyticsApplication($this->source, $this->message->metadata());
    }
}
