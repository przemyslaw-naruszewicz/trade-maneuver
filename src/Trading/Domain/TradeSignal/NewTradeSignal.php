<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Domain\TradeSignal;

use TradeManeuver\Trading\Domain\TradeSignal\Event\TradeSignalReceived;
use TradeManeuver\Trading\Domain\TradeSignal\Event\TradeSignalRejected;

/**
 * A new trade signal together with the event of its intake, which the use case dispatches after adding the trade
 * signal: `TradeSignalReceived` for a valid trade signal, `TradeSignalRejected` for one whose message violates the
 * contract.
 */
final readonly class NewTradeSignal
{
    public function __construct(
        public TradeSignal $tradeSignal,
        public TradeSignalReceived|TradeSignalRejected $event,
    ) {}
}
