<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Application\Order\Command\EndOrderSignalValidity;

use TradeManeuver\Trading\Domain\Order\ValueObject\ClientOrderId;

final readonly class EndOrderSignalValidityCommandHandler
{
    public function handle(EndOrderSignalValidityCommand $command): ?ClientOrderId
    {
        return null;
    }
}
