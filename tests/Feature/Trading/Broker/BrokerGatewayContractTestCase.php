<?php

declare(strict_types=1);

namespace Tests\Feature\Trading\Broker;

use Tests\Support\Trading\CapturingCommandBus;
use Tests\TestCase;
use TradeManeuver\Trading\Application\Order\Command\RecordOrderCancellation\RecordOrderCancellationCommand;
use TradeManeuver\Trading\Application\Order\Command\RecordOrderCancellationByBroker\RecordOrderCancellationByBrokerCommand;
use TradeManeuver\Trading\Application\Order\Command\RecordOrderFill\RecordOrderFillCommand;
use TradeManeuver\Trading\Application\Port\BrokerGatewayInterface;
use TradeManeuver\Trading\Application\Port\CommandBusInterface;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\ValueObject\BrokerageAccount;
use TradeManeuver\Trading\Domain\Order\Enum\OrderDirection;
use TradeManeuver\Trading\Domain\Order\Enum\StatusAtBroker;
use TradeManeuver\Trading\Domain\Order\ValueObject\BrokerOrderId;
use TradeManeuver\Trading\Domain\Order\ValueObject\ClientOrderId;
use TradeManeuver\Trading\Domain\Order\ValueObject\ExecutedQuantity;
use TradeManeuver\Trading\Domain\Order\ValueObject\LimitPrice;
use TradeManeuver\Trading\Domain\Order\ValueObject\OrderId;
use TradeManeuver\Trading\Domain\Order\ValueObject\OrderQuantity;
use TradeManeuver\Trading\Domain\Order\ValueObject\OrderRejection;
use TradeManeuver\Trading\Domain\Order\ValueObject\OrderSubmission;
use TradeManeuver\Trading\Domain\TradeSignal\ValueObject\Instrument;
use TradeManeuver\Trading\Domain\TradeSignal\ValueObject\Mic;

/**
 * The port tests that every broker gateway passes: the simulated broker and the deterministic fake used in tests.
 */
abstract class BrokerGatewayContractTestCase extends TestCase
{
    protected const string FIRST_ORDER_ID = '01a26a00-0000-7000-8000-000000000001';

    protected const string SECOND_ORDER_ID = '01a26a00-0000-7000-8000-000000000002';

    /**
     * A broker gateway that lists DEMO_A as available and DEMO_H as unavailable, both quoted in EUR, knows no other
     * instrument on the exchange DEMO apart from those it scripts, fills every order for DEMO_A completely, fills
     * every order for DEMO_B in parts, 12 units at its first report and 4 more at its second, accepts every order for
     * DEMO_C and never fills it, rejects every order for DEMO_D, and fills every order for DEMO_E by 5 units at its first
     * report and cancels the remainder on its own at its second.
     */
    abstract protected function gateway(): BrokerGatewayInterface;

    /**
     * Lets the broker gateway report the fills of the orders it accepted, the cancellations it was asked for, and the
     * cancellations it made on its own through the command bus, as the broker does.
     */
    abstract protected function deliverBrokerReports(BrokerGatewayInterface $gateway, CommandBusInterface $commandBus): void;

    public function test_a_submitted_order_is_accepted_under_a_broker_order_identity_of_its_own(): void
    {
        $gateway = $this->gateway();

        $first = $gateway->submitOrder(self::submissionOf(self::FIRST_ORDER_ID));
        $second = $gateway->submitOrder(self::submissionOf(self::SECOND_ORDER_ID));

        $this->assertInstanceOf(BrokerOrderId::class, $first);
        $this->assertInstanceOf(BrokerOrderId::class, $second);
        $this->assertNotSame('', $first->toString());
        $this->assertNotSame($first->toString(), $second->toString());
    }

    public function test_a_repeated_submission_with_the_same_client_order_identity_returns_the_broker_order_identity_of_the_first(): void
    {
        $gateway = $this->gateway();

        $first = $gateway->submitOrder(self::submissionOf(self::FIRST_ORDER_ID));
        $repeated = $gateway->submitOrder(self::submissionOf(self::FIRST_ORDER_ID));

        $this->assertInstanceOf(BrokerOrderId::class, $first);
        $this->assertInstanceOf(BrokerOrderId::class, $repeated);
        $this->assertSame($first->toString(), $repeated->toString());
    }

    public function test_a_submitted_order_that_the_broker_refuses_is_rejected_with_a_reason(): void
    {
        $result = $this->gateway()->submitOrder(self::submissionOf(self::FIRST_ORDER_ID, 'DEMO_D'));

        $this->assertInstanceOf(OrderRejection::class, $result);
        $this->assertNotSame('', trim($result->reason()));
    }

    public function test_a_repeated_submission_of_a_rejected_order_is_rejected_again(): void
    {
        $gateway = $this->gateway();

        $first = $gateway->submitOrder(self::submissionOf(self::FIRST_ORDER_ID, 'DEMO_D'));
        $repeated = $gateway->submitOrder(self::submissionOf(self::FIRST_ORDER_ID, 'DEMO_D'));

        $this->assertInstanceOf(OrderRejection::class, $first);
        $this->assertEquals($first, $repeated);
    }

    public function test_a_rejected_order_delivers_no_fill(): void
    {
        $gateway = $this->gateway();
        $gateway->submitOrder(self::submissionOf(self::FIRST_ORDER_ID, 'DEMO_D'));
        $commandBus = new CapturingCommandBus;

        $this->deliverBrokerReports($gateway, $commandBus);

        $this->assertSame([], $commandBus->commands);
    }

    public function test_the_fill_of_an_accepted_order_is_delivered_as_a_command_with_its_client_order_identity_and_executed_quantity(): void
    {
        $gateway = $this->gateway();
        $gateway->submitOrder(self::submissionOf(self::FIRST_ORDER_ID));
        $commandBus = new CapturingCommandBus;

        $this->deliverBrokerReports($gateway, $commandBus);

        $this->assertNotEmpty($commandBus->commands, 'The fill was expected to be delivered.');
        foreach ($commandBus->commands as $command) {
            $this->assertEquals(new RecordOrderFillCommand(ClientOrderId::of(new OrderId(self::FIRST_ORDER_ID)), ExecutedQuantity::of(19)), $command);
        }
    }

    public function test_the_partial_fills_of_an_accepted_order_are_delivered_as_commands_with_the_executed_quantity_so_far(): void
    {
        $gateway = $this->gateway();
        $gateway->submitOrder(self::submissionOf(self::FIRST_ORDER_ID, 'DEMO_B', 28));
        $commandBus = new CapturingCommandBus;
        $clientOrderId = ClientOrderId::of(new OrderId(self::FIRST_ORDER_ID));

        $this->deliverBrokerReports($gateway, $commandBus);
        $this->assertEquals([new RecordOrderFillCommand($clientOrderId, ExecutedQuantity::of(12))], $commandBus->commands);
        $this->deliverBrokerReports($gateway, $commandBus);

        $this->assertEquals([
            new RecordOrderFillCommand($clientOrderId, ExecutedQuantity::of(12)),
            new RecordOrderFillCommand($clientOrderId, ExecutedQuantity::of(16)),
        ], $commandBus->commands);
    }

    public function test_the_cancellation_of_a_partly_filled_order_is_confirmed_as_a_command_with_its_client_order_identity_and_the_executed_quantity(): void
    {
        $gateway = $this->gateway();
        $gateway->submitOrder(self::submissionOf(self::FIRST_ORDER_ID, 'DEMO_B', 28));
        $commandBus = new CapturingCommandBus;
        $clientOrderId = ClientOrderId::of(new OrderId(self::FIRST_ORDER_ID));
        $this->deliverBrokerReports($gateway, $commandBus);

        $gateway->cancelOrder($clientOrderId);
        $this->deliverBrokerReports($gateway, $commandBus);

        $this->assertEquals([
            new RecordOrderFillCommand($clientOrderId, ExecutedQuantity::of(12)),
            new RecordOrderCancellationCommand($clientOrderId, ExecutedQuantity::of(12)),
        ], $commandBus->commands);
    }

    public function test_a_cancelled_order_gets_no_more_fills(): void
    {
        $gateway = $this->gateway();
        $gateway->submitOrder(self::submissionOf(self::FIRST_ORDER_ID, 'DEMO_B', 28));
        $commandBus = new CapturingCommandBus;
        $clientOrderId = ClientOrderId::of(new OrderId(self::FIRST_ORDER_ID));
        $this->deliverBrokerReports($gateway, $commandBus);
        $gateway->cancelOrder($clientOrderId);

        $this->deliverBrokerReports($gateway, $commandBus);
        $this->deliverBrokerReports($gateway, $commandBus);

        $fills = array_values(array_filter($commandBus->commands, fn (object $command): bool => $command instanceof RecordOrderFillCommand));
        $this->assertEquals([new RecordOrderFillCommand($clientOrderId, ExecutedQuantity::of(12))], $fills);
    }

    public function test_the_cancellation_of_an_order_with_no_fill_is_confirmed_with_the_executed_quantity_zero(): void
    {
        $gateway = $this->gateway();
        $gateway->submitOrder(self::submissionOf(self::FIRST_ORDER_ID, 'DEMO_C', 7));
        $commandBus = new CapturingCommandBus;
        $clientOrderId = ClientOrderId::of(new OrderId(self::FIRST_ORDER_ID));
        $this->deliverBrokerReports($gateway, $commandBus);

        $gateway->cancelOrder($clientOrderId);
        $this->deliverBrokerReports($gateway, $commandBus);

        $this->assertEquals([new RecordOrderCancellationCommand($clientOrderId, ExecutedQuantity::none())], $commandBus->commands);
    }

    public function test_a_repeated_cancellation_request_changes_nothing(): void
    {
        $gateway = $this->gateway();
        $gateway->submitOrder(self::submissionOf(self::FIRST_ORDER_ID, 'DEMO_C', 7));
        $commandBus = new CapturingCommandBus;
        $clientOrderId = ClientOrderId::of(new OrderId(self::FIRST_ORDER_ID));
        $gateway->cancelOrder($clientOrderId);
        $this->deliverBrokerReports($gateway, $commandBus);

        $gateway->cancelOrder($clientOrderId);
        $this->deliverBrokerReports($gateway, $commandBus);

        $this->assertNotEmpty($commandBus->commands, 'The cancellation was expected to be confirmed.');
        foreach ($commandBus->commands as $command) {
            $this->assertEquals(new RecordOrderCancellationCommand($clientOrderId, ExecutedQuantity::none()), $command);
        }
    }

    public function test_a_cancellation_request_for_an_order_filled_completely_is_too_late_and_changes_nothing(): void
    {
        $gateway = $this->gateway();
        $gateway->submitOrder(self::submissionOf(self::FIRST_ORDER_ID));
        $commandBus = new CapturingCommandBus;
        $clientOrderId = ClientOrderId::of(new OrderId(self::FIRST_ORDER_ID));
        $this->deliverBrokerReports($gateway, $commandBus);

        $gateway->cancelOrder($clientOrderId);
        $this->deliverBrokerReports($gateway, $commandBus);

        $this->assertNotEmpty($commandBus->commands, 'The fill was expected to be delivered.');
        foreach ($commandBus->commands as $command) {
            $this->assertEquals(new RecordOrderFillCommand($clientOrderId, ExecutedQuantity::of(19)), $command);
        }
    }

    public function test_a_cancellation_request_for_an_order_the_broker_does_not_hold_changes_nothing(): void
    {
        $gateway = $this->gateway();
        $commandBus = new CapturingCommandBus;

        $gateway->cancelOrder(ClientOrderId::of(new OrderId(self::FIRST_ORDER_ID)));
        $this->deliverBrokerReports($gateway, $commandBus);

        $this->assertSame([], $commandBus->commands);
    }

    public function test_a_cancellation_the_broker_makes_on_its_own_is_delivered_as_a_command_with_its_client_order_identity_and_the_executed_quantity(): void
    {
        $gateway = $this->gateway();
        $gateway->submitOrder(self::submissionOf(self::FIRST_ORDER_ID, 'DEMO_E', 14));
        $commandBus = new CapturingCommandBus;
        $clientOrderId = ClientOrderId::of(new OrderId(self::FIRST_ORDER_ID));

        $this->deliverBrokerReports($gateway, $commandBus);
        $this->assertEquals([new RecordOrderFillCommand($clientOrderId, ExecutedQuantity::of(5))], $commandBus->commands);
        $this->deliverBrokerReports($gateway, $commandBus);

        $this->assertEquals([
            new RecordOrderFillCommand($clientOrderId, ExecutedQuantity::of(5)),
            new RecordOrderCancellationByBrokerCommand($clientOrderId, ExecutedQuantity::of(5)),
        ], $commandBus->commands);
    }

    public function test_an_order_the_broker_cancelled_on_its_own_gets_no_more_fills_and_a_later_cancellation_request_changes_nothing(): void
    {
        $gateway = $this->gateway();
        $gateway->submitOrder(self::submissionOf(self::FIRST_ORDER_ID, 'DEMO_E', 14));
        $commandBus = new CapturingCommandBus;
        $clientOrderId = ClientOrderId::of(new OrderId(self::FIRST_ORDER_ID));
        $this->deliverBrokerReports($gateway, $commandBus);
        $this->deliverBrokerReports($gateway, $commandBus);

        $gateway->cancelOrder($clientOrderId);
        $this->deliverBrokerReports($gateway, $commandBus);

        $this->assertEquals([new RecordOrderFillCommand($clientOrderId, ExecutedQuantity::of(5))], self::commandsOf(RecordOrderFillCommand::class, $commandBus));
        $this->assertSame([], self::commandsOf(RecordOrderCancellationCommand::class, $commandBus), 'A cancellation request after the broker cancelled the order on its own was expected to confirm nothing.');
        $this->assertNotEmpty(self::commandsOf(RecordOrderCancellationByBrokerCommand::class, $commandBus));
        foreach (self::commandsOf(RecordOrderCancellationByBrokerCommand::class, $commandBus) as $command) {
            $this->assertEquals(new RecordOrderCancellationByBrokerCommand($clientOrderId, ExecutedQuantity::of(5)), $command);
        }
    }

    public function test_a_cancellation_requested_before_the_broker_cancels_on_its_own_is_confirmed_as_requested(): void
    {
        $gateway = $this->gateway();
        $gateway->submitOrder(self::submissionOf(self::FIRST_ORDER_ID, 'DEMO_E', 14));
        $commandBus = new CapturingCommandBus;
        $clientOrderId = ClientOrderId::of(new OrderId(self::FIRST_ORDER_ID));
        $this->deliverBrokerReports($gateway, $commandBus);

        $gateway->cancelOrder($clientOrderId);
        $this->deliverBrokerReports($gateway, $commandBus);

        $this->assertEquals([
            new RecordOrderFillCommand($clientOrderId, ExecutedQuantity::of(5)),
            new RecordOrderCancellationCommand($clientOrderId, ExecutedQuantity::of(5)),
        ], $commandBus->commands);
    }

    public function test_a_status_query_finds_an_order_the_broker_cancelled_on_its_own_cancelled_with_the_quantity_executed_in_all(): void
    {
        $gateway = $this->gateway();
        $brokerOrderId = $gateway->submitOrder(self::submissionOf(self::FIRST_ORDER_ID, 'DEMO_E', 14));
        $this->assertInstanceOf(BrokerOrderId::class, $brokerOrderId);
        $this->deliverBrokerReports($gateway, new CapturingCommandBus);
        $this->deliverBrokerReports($gateway, new CapturingCommandBus);

        $answer = $gateway->queryOrderStatus(ClientOrderId::of(new OrderId(self::FIRST_ORDER_ID)));

        $this->assertSame(StatusAtBroker::Cancelled, $answer->status());
        $this->assertSame($brokerOrderId->toString(), $answer->brokerOrderId()->toString());
        $this->assertSame(5, $answer->executedQuantity()->units());
    }

    public function test_a_status_query_finds_an_accepted_order_open_under_its_broker_order_identity_with_nothing_executed(): void
    {
        $gateway = $this->gateway();
        $brokerOrderId = $gateway->submitOrder(self::submissionOf(self::FIRST_ORDER_ID, 'DEMO_C', 7));
        $this->assertInstanceOf(BrokerOrderId::class, $brokerOrderId);

        $answer = $gateway->queryOrderStatus(ClientOrderId::of(new OrderId(self::FIRST_ORDER_ID)));

        $this->assertSame(StatusAtBroker::Open, $answer->status());
        $this->assertSame($brokerOrderId->toString(), $answer->brokerOrderId()->toString());
        $this->assertSame(0, $answer->executedQuantity()->units());
    }

    public function test_a_status_query_finds_a_partly_filled_order_open_with_the_quantity_executed_so_far(): void
    {
        $gateway = $this->gateway();
        $brokerOrderId = $gateway->submitOrder(self::submissionOf(self::FIRST_ORDER_ID, 'DEMO_B', 28));
        $this->assertInstanceOf(BrokerOrderId::class, $brokerOrderId);
        $this->deliverBrokerReports($gateway, new CapturingCommandBus);

        $answer = $gateway->queryOrderStatus(ClientOrderId::of(new OrderId(self::FIRST_ORDER_ID)));

        $this->assertSame(StatusAtBroker::Open, $answer->status());
        $this->assertSame($brokerOrderId->toString(), $answer->brokerOrderId()->toString());
        $this->assertSame(12, $answer->executedQuantity()->units());
    }

    public function test_a_status_query_finds_a_completely_filled_order_filled_with_its_entire_quantity_executed(): void
    {
        $gateway = $this->gateway();
        $brokerOrderId = $gateway->submitOrder(self::submissionOf(self::FIRST_ORDER_ID));
        $this->assertInstanceOf(BrokerOrderId::class, $brokerOrderId);
        $this->deliverBrokerReports($gateway, new CapturingCommandBus);

        $answer = $gateway->queryOrderStatus(ClientOrderId::of(new OrderId(self::FIRST_ORDER_ID)));

        $this->assertSame(StatusAtBroker::Filled, $answer->status());
        $this->assertSame($brokerOrderId->toString(), $answer->brokerOrderId()->toString());
        $this->assertSame(19, $answer->executedQuantity()->units());
    }

    public function test_a_status_query_finds_a_cancelled_order_cancelled_with_the_quantity_executed_in_all(): void
    {
        $gateway = $this->gateway();
        $brokerOrderId = $gateway->submitOrder(self::submissionOf(self::FIRST_ORDER_ID, 'DEMO_B', 28));
        $this->assertInstanceOf(BrokerOrderId::class, $brokerOrderId);
        $clientOrderId = ClientOrderId::of(new OrderId(self::FIRST_ORDER_ID));
        $this->deliverBrokerReports($gateway, new CapturingCommandBus);
        $gateway->cancelOrder($clientOrderId);
        $this->deliverBrokerReports($gateway, new CapturingCommandBus);

        $answer = $gateway->queryOrderStatus($clientOrderId);

        $this->assertSame(StatusAtBroker::Cancelled, $answer->status());
        $this->assertSame($brokerOrderId->toString(), $answer->brokerOrderId()->toString());
        $this->assertSame(12, $answer->executedQuantity()->units());
    }

    public function test_a_status_query_finds_a_rejected_order_rejected_with_the_reason_of_its_rejection(): void
    {
        $gateway = $this->gateway();
        $rejection = $gateway->submitOrder(self::submissionOf(self::FIRST_ORDER_ID, 'DEMO_D'));
        $this->assertInstanceOf(OrderRejection::class, $rejection);

        $answer = $gateway->queryOrderStatus(ClientOrderId::of(new OrderId(self::FIRST_ORDER_ID)));

        $this->assertSame(StatusAtBroker::Rejected, $answer->status());
        $this->assertEquals($rejection, $answer->rejection());
        $this->assertSame(0, $answer->executedQuantity()->units());
    }

    public function test_a_status_query_finds_each_order_under_its_own_client_order_identity(): void
    {
        $gateway = $this->gateway();
        $gateway->submitOrder(self::submissionOf(self::FIRST_ORDER_ID, 'DEMO_D'));
        $second = $gateway->submitOrder(self::submissionOf(self::SECOND_ORDER_ID, 'DEMO_C', 7));
        $this->assertInstanceOf(BrokerOrderId::class, $second);

        $answer = $gateway->queryOrderStatus(ClientOrderId::of(new OrderId(self::SECOND_ORDER_ID)));

        $this->assertSame(StatusAtBroker::Open, $answer->status());
        $this->assertSame($second->toString(), $answer->brokerOrderId()->toString());
    }

    public function test_a_status_query_for_an_order_the_broker_does_not_hold_answers_that_the_broker_does_not_know_it(): void
    {
        $gateway = $this->gateway();
        $gateway->submitOrder(self::submissionOf(self::FIRST_ORDER_ID, 'DEMO_C', 7));

        $answer = $gateway->queryOrderStatus(ClientOrderId::of(new OrderId(self::SECOND_ORDER_ID)));

        $this->assertSame(StatusAtBroker::Unknown, $answer->status());
        $this->assertSame(0, $answer->executedQuantity()->units());
    }

    public function test_the_lookup_of_an_available_instrument_returns_its_availability_and_quote_currency(): void
    {
        $listing = $this->gateway()->lookUpInstrument(new Instrument('DEMO_A', new Mic('DEMO')));

        $this->assertNotNull($listing);
        $this->assertTrue($listing->isAvailable());
        $this->assertSame('EUR', $listing->quoteCurrency()->getCurrencyCode());
    }

    public function test_the_lookup_of_an_unavailable_instrument_returns_its_availability_and_quote_currency(): void
    {
        $listing = $this->gateway()->lookUpInstrument(new Instrument('DEMO_H', new Mic('DEMO')));

        $this->assertNotNull($listing);
        $this->assertFalse($listing->isAvailable());
        $this->assertSame('EUR', $listing->quoteCurrency()->getCurrencyCode());
    }

    public function test_the_lookup_of_an_unknown_instrument_returns_nothing(): void
    {
        $this->assertNull($this->gateway()->lookUpInstrument(new Instrument('DEMO_X', new Mic('DEMO'))));
    }

    public function test_an_instrument_is_identified_by_its_symbol_together_with_its_exchange(): void
    {
        $this->assertNull($this->gateway()->lookUpInstrument(new Instrument('DEMO_A', new Mic('DEM0'))));
    }

    /**
     * @template T of object
     *
     * @param  class-string<T>  $type
     * @return list<T> the commands of the type that the command bus received, in order
     */
    private static function commandsOf(string $type, CapturingCommandBus $commandBus): array
    {
        return array_values(array_filter($commandBus->commands, fn (object $command): bool => $command instanceof $type));
    }

    protected static function submissionOf(string $orderId, string $symbol = 'DEMO_A', int $quantity = 19): OrderSubmission
    {
        return new OrderSubmission(
            ClientOrderId::of(new OrderId($orderId)),
            new BrokerageAccount('DEMO-ACCOUNT-1'),
            new Instrument($symbol, new Mic('DEMO')),
            OrderDirection::Buy,
            OrderQuantity::of($quantity),
            LimitPrice::of('10.38', 'EUR'),
        );
    }
}
