<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Application\TradeSignal\Command\ReceiveTradeSignal;

use TradeManeuver\Trading\Application\Audit\AuditContext;
use TradeManeuver\Trading\Application\Port\CommandInterface;

/**
 * A delivered `tm.trade-signal.v1` message: its raw body and the authenticated identity of its publisher, the
 * RabbitMQ user given by the AMQP `user_id` property, or null when the delivery carries none. The publisher is the
 * actor, because the command carries no checked source.
 *
 * @implements CommandInterface<TradeSignalIntakeResult>
 */
final readonly class ReceiveTradeSignalCommand implements CommandInterface
{
    public function __construct(
        public string $body,
        public ?string $publisherIdentity,
    ) {}

    public function auditContext(): AuditContext
    {
        return new AuditContext('publisher:'.($this->publisherIdentity ?? ''));
    }
}
