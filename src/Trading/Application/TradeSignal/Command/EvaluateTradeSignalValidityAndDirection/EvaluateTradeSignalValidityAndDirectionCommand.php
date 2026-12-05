<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Application\TradeSignal\Command\EvaluateTradeSignalValidityAndDirection;

use TradeManeuver\Trading\Application\Audit\AuditContext;
use TradeManeuver\Trading\Application\Port\CommandInterface;
use TradeManeuver\Trading\Domain\TradeSignal\ValueObject\Instrument;
use TradeManeuver\Trading\Domain\TradeSignal\ValueObject\TradeSignalId;

/**
 * The first step of a trade signal's evaluation: its validity and direction. The result is the instrument to look up
 * for the instrument checks, or null when they do not run.
 *
 * @implements CommandInterface<Instrument|null>
 */
final readonly class EvaluateTradeSignalValidityAndDirectionCommand implements CommandInterface
{
    public function __construct(public TradeSignalId $tradeSignalId) {}

    public function auditContext(): AuditContext
    {
        return AuditContext::ofTradeManeuver();
    }
}
