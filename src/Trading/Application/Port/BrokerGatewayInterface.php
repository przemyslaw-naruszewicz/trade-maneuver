<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Application\Port;

use TradeManeuver\Trading\Application\Port\Exception\BrokerUnavailableException;
use TradeManeuver\Trading\Domain\Order\ValueObject\BrokerOrderId;
use TradeManeuver\Trading\Domain\Order\ValueObject\ClientOrderId;
use TradeManeuver\Trading\Domain\Order\ValueObject\OrderRejection;
use TradeManeuver\Trading\Domain\Order\ValueObject\OrderStatusAtBroker;
use TradeManeuver\Trading\Domain\Order\ValueObject\OrderSubmission;
use TradeManeuver\Trading\Domain\TradeSignal\ValueObject\Instrument;
use TradeManeuver\Trading\Domain\TradeSignal\ValueObject\InstrumentListing;

/**
 * The operations Trade Maneuver performs at the broker. The broker reports fills through the application command
 * `RecordOrderFillCommand`, the cancellations it confirms through `RecordOrderCancellationCommand`, and the
 * cancellations it makes on its own through `RecordOrderCancellationByBrokerCommand`, which any broker gateway adapter
 * sends through the command bus.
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

    /**
     * Asks the broker to cancel the remainder of the order it holds under the client order identity. The broker
     * confirms the cancellation later, through `RecordOrderCancellationCommand`. A repeated request changes nothing,
     * and a request for an order the broker no longer holds open, such as one it filled completely, is too late and
     * changes nothing either.
     *
     * @throws BrokerUnavailableException when the broker does not confirm that it received the request, for example
     *                                    after a timeout, so the request is to be made again
     */
    public function cancelOrder(ClientOrderId $clientOrderId): void;

    /**
     * Asks the broker for the status of the order it holds under the client order identity: open with the quantity
     * executed so far, filled, cancelled with the quantity executed in all, or rejected with the order rejection; or
     * the answer that the broker does not know the order, when it holds none under that identity.
     *
     * @throws BrokerUnavailableException when the broker does not answer, for example after a timeout
     */
    public function queryOrderStatus(ClientOrderId $clientOrderId): OrderStatusAtBroker;
}
