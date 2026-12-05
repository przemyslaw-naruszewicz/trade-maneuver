<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Application\TradeSignal\Command\CreateOrderForTradeSignal;

use TradeManeuver\Trading\Application\Audit\AuditContext;
use TradeManeuver\Trading\Application\Port\CommandInterface;
use TradeManeuver\Trading\Domain\TradeSignal\ValueObject\TradeSignalId;

/**
 * The last step of a trade signal's evaluation: the order of a trade signal that passed the instrument checks.
 *
 * @implements CommandInterface<null>
 */
final readonly class CreateOrderForTradeSignalCommand implements CommandInterface
{
    public function __construct(public TradeSignalId $tradeSignalId) {}

    public function auditContext(): AuditContext
    {
        return AuditContext::ofTradeManeuver();
    }
}
