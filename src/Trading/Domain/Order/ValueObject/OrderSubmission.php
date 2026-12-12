<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Domain\Order\ValueObject;

use TradeManeuver\Trading\Domain\InvestmentConfiguration\ValueObject\BrokerageAccount;
use TradeManeuver\Trading\Domain\Order\Enum\OrderDirection;
use TradeManeuver\Trading\Domain\TradeSignal\ValueObject\Instrument;

/**
 * What the broker receives when an order is submitted: a limit order under the client order identity, through the
 * brokerage account of the order's snapshot. It executes only in the regular trading session and stays open across
 * sessions until Trade Maneuver cancels it.
 */
final readonly class OrderSubmission
{
    public function __construct(
        public ClientOrderId $clientOrderId,
        public BrokerageAccount $brokerageAccount,
        public Instrument $instrument,
        public OrderDirection $direction,
        public OrderQuantity $quantity,
        public LimitPrice $limitPrice,
    ) {}
}
