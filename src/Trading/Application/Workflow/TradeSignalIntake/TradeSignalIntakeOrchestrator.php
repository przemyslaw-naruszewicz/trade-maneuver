<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Application\Workflow\TradeSignalIntake;

use TradeManeuver\Trading\Application\TradeSignal\Command\ReceiveTradeSignal\TradeSignalIntakeResult;

final readonly class TradeSignalIntakeOrchestrator
{
    public function receive(string $body, ?string $publisherIdentity): TradeSignalIntakeResult
    {
        return TradeSignalIntakeResult::Accepted;
    }
}
