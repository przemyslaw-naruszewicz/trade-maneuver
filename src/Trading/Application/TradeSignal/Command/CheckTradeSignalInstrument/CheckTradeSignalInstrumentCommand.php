<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Application\TradeSignal\Command\CheckTradeSignalInstrument;

use TradeManeuver\Trading\Application\Audit\AuditContext;
use TradeManeuver\Trading\Application\Port\CommandInterface;
use TradeManeuver\Trading\Domain\TradeSignal\ValueObject\InstrumentListing;
use TradeManeuver\Trading\Domain\TradeSignal\ValueObject\TradeSignalId;

/**
 * The instrument checks of a trade signal's evaluation against the broker's listing of its instrument, or against no
 * listing when the broker does not list it.
 *
 * @implements CommandInterface<null>
 */
final readonly class CheckTradeSignalInstrumentCommand implements CommandInterface
{
    public function __construct(
        public TradeSignalId $tradeSignalId,
        public ?InstrumentListing $listing,
    ) {}

    public function auditContext(): AuditContext
    {
        return AuditContext::ofTradeManeuver();
    }
}
