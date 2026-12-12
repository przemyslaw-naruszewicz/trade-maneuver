<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Application\Port;

use TradeManeuver\Trading\Application\Port\Exception\BrokerUnavailableException;
use TradeManeuver\Trading\Domain\Order\ValueObject\BrokerOrderId;
use TradeManeuver\Trading\Domain\Order\ValueObject\OrderRejection;
use TradeManeuver\Trading\Domain\Order\ValueObject\OrderSubmission;
use TradeManeuver\Trading\Domain\TradeSignal\ValueObject\Instrument;
use TradeManeuver\Trading\Domain\TradeSignal\ValueObject\InstrumentListing;

/**
 * The operations Trade Maneuver performs at the broker. The broker reports fills through the application command
 * `RecordOrderFillCommand`, which any broker gateway adapter sends through the command bus.
 */
interface BrokerGatewayInterface
{
    /**
     * Looks up an instrument by its symbol and MIC; null when the broker does not know it.
     *
     * @throws BrokerUnavailableException when the broker does not answer, a recoverable failure
     */
    public function lookUpInstrument(Instrument $instrument): ?InstrumentListing;

    /**
     * Submits a limit buy order under its client order identity and returns the identity the broker gave the order it
     * accepted, or the order rejection when the broker refuses to accept it. A repeated submission with the same client
     * order identity creates no second order and returns the same result.
     *
     * @throws BrokerUnavailableException when the broker does not confirm the submission, for example after a timeout
     *                                    or a lost connection, so its outcome is uncertain
     */
    public function submitOrder(OrderSubmission $submission): BrokerOrderId|OrderRejection;
}
