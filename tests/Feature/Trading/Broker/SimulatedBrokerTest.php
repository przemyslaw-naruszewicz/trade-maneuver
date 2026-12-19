<?php

declare(strict_types=1);

namespace Tests\Feature\Trading\Broker;

use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Trading\CapturingCommandBus;
use TradeManeuver\Trading\Application\Order\Command\RecordOrderCancellation\RecordOrderCancellationCommand;
use TradeManeuver\Trading\Application\Order\Command\RecordOrderCancellationByBroker\RecordOrderCancellationByBrokerCommand;
use TradeManeuver\Trading\Application\Order\Command\RecordOrderFill\RecordOrderFillCommand;
use TradeManeuver\Trading\Application\Port\BrokerGatewayInterface;
use TradeManeuver\Trading\Application\Port\CommandBusInterface;
use TradeManeuver\Trading\Application\Port\Exception\BrokerUnavailableException;
use TradeManeuver\Trading\Domain\Order\Enum\StatusAtBroker;
use TradeManeuver\Trading\Domain\Order\ValueObject\BrokerOrderId;
use TradeManeuver\Trading\Domain\Order\ValueObject\ClientOrderId;
use TradeManeuver\Trading\Domain\Order\ValueObject\ExecutedQuantity;
use TradeManeuver\Trading\Domain\Order\ValueObject\OrderId;
use TradeManeuver\Trading\Domain\Order\ValueObject\OrderRejection;
use TradeManeuver\Trading\Domain\TradeSignal\ValueObject\Instrument;
use TradeManeuver\Trading\Domain\TradeSignal\ValueObject\Mic;
use TradeManeuver\Trading\Infrastructure\Broker\SimulatedBroker;
use TradeManeuver\Trading\Infrastructure\Broker\SimulatedBrokerStep;

/**
 * The simulated broker at its own boundary, with the catalogue it ships with. Its state is in PostgreSQL, written on a
 * connection of its own, so the tests truncate the tables instead of wrapping them in a transaction.
 */
final class SimulatedBrokerTest extends BrokerGatewayContractTestCase
{
    use DatabaseTruncation;

    public function test_the_shipped_catalogue_holds_only_demo_symbols_on_the_exchange_demo(): void
    {
        $catalogue = config('trading.simulated_broker.instruments');

        $this->assertIsArray($catalogue);
        $this->assertNotEmpty($catalogue);
        foreach ($catalogue as $entry) {
            $this->assertStringStartsWith('DEMO_', $entry['symbol']);
            $this->assertSame('DEMO', $entry['exchange']);
        }
    }

    public function test_the_shipped_catalogue_lists_demo_g_as_available_and_quoted_in_usd(): void
    {
        $listing = $this->gateway()->lookUpInstrument(new Instrument('DEMO_G', new Mic('DEMO')));

        $this->assertNotNull($listing);
        $this->assertTrue($listing->isAvailable());
        $this->assertSame('USD', $listing->quoteCurrency()->getCurrencyCode());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function instrumentsOfTheBrowserTests(): iterable
    {
        yield 'DEMO_B' => ['DEMO_B'];
        yield 'DEMO_C' => ['DEMO_C'];
        yield 'DEMO_F' => ['DEMO_F'];
    }

    #[DataProvider('instrumentsOfTheBrowserTests')]
    public function test_the_shipped_catalogue_lists_the_instrument_on_the_exchange_demo_as_available_and_quoted_in_eur(string $symbol): void
    {
        $listing = $this->gateway()->lookUpInstrument(new Instrument($symbol, new Mic('DEMO')));

        $this->assertNotNull($listing);
        $this->assertTrue($listing->isAvailable());
        $this->assertSame('EUR', $listing->quoteCurrency()->getCurrencyCode());
    }

    public function test_outside_the_test_bindings_the_container_resolves_the_broker_gateway_to_the_simulated_broker(): void
    {
        // Larastan infers the type from the binding, which is what this test checks at runtime.
        /** @var BrokerGatewayInterface $gateway */
        $gateway = $this->app->make(BrokerGatewayInterface::class);

        $this->assertInstanceOf(SimulatedBroker::class, $gateway);
    }

    /**
     * @return iterable<string, array{array<mixed>, string}>
     */
    public static function invalidCatalogues(): iterable
    {
        $entry = ['symbol' => 'DEMO_A', 'exchange' => 'DEMO', 'quote_currency' => 'EUR', 'available' => true];

        yield 'not an entry' => [['DEMO_A'], 'Each entry in trading.simulated_broker.instruments needs a non-empty string "quote_currency".'];
        yield 'empty symbol' => [[[...$entry, 'symbol' => '']], 'Each entry in trading.simulated_broker.instruments needs a non-empty string "symbol".'];
        yield 'no exchange' => [[array_diff_key($entry, ['exchange' => true])], 'Each entry in trading.simulated_broker.instruments needs a non-empty string "exchange".'];
        yield 'availability as a string' => [[[...$entry, 'available' => 'yes']], 'Each entry in trading.simulated_broker.instruments needs a boolean "available".'];
    }

    /**
     * @param  array<mixed>  $catalogue
     */
    #[DataProvider('invalidCatalogues')]
    public function test_an_invalid_catalogue_entry_is_refused(array $catalogue, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        $this->simulatedBrokerWith($catalogue);
    }

    public function test_a_new_instance_sees_the_orders_accepted_through_another_instance(): void
    {
        $first = $this->gateway();
        $accepted = $first->submitOrder(self::submissionOf(self::FIRST_ORDER_ID));

        $second = $this->gateway();
        $repeated = $second->submitOrder(self::submissionOf(self::FIRST_ORDER_ID));

        $this->assertNotSame($first, $second);
        $this->assertInstanceOf(BrokerOrderId::class, $accepted);
        $this->assertInstanceOf(BrokerOrderId::class, $repeated);
        $this->assertSame($accepted->toString(), $repeated->toString());
    }

    public function test_rolling_back_a_trading_transaction_does_not_remove_an_order_the_simulated_broker_accepted(): void
    {
        DB::beginTransaction();
        $accepted = $this->gateway()->submitOrder(self::submissionOf(self::FIRST_ORDER_ID));
        DB::rollBack();

        $repeated = $this->gateway()->submitOrder(self::submissionOf(self::FIRST_ORDER_ID));

        $this->assertInstanceOf(BrokerOrderId::class, $accepted);
        $this->assertInstanceOf(BrokerOrderId::class, $repeated);
        $this->assertSame($accepted->toString(), $repeated->toString());
    }

    public function test_the_shipped_catalogue_fills_an_order_for_demo_a_completely_at_its_limit_price_and_leaves_an_order_for_demo_c_open(): void
    {
        $gateway = $this->gateway();
        $gateway->submitOrder(self::submissionOf(self::FIRST_ORDER_ID, 'DEMO_A'));
        $gateway->submitOrder(self::submissionOf(self::SECOND_ORDER_ID, 'DEMO_C'));
        $commandBus = new CapturingCommandBus;

        $this->deliverBrokerReports($gateway, $commandBus);

        $this->assertEquals([new RecordOrderFillCommand(ClientOrderId::of(new OrderId(self::FIRST_ORDER_ID)), ExecutedQuantity::of(19))], $commandBus->commands);
        $orders = DB::table('simulated_broker_orders')->orderBy('client_order_id')->get(['client_order_id', 'status', 'executed_quantity', 'fill_price']);
        $this->assertEquals([
            (object) ['client_order_id' => 'tm-'.self::FIRST_ORDER_ID, 'status' => 'filled', 'executed_quantity' => 19, 'fill_price' => '10.38'],
            (object) ['client_order_id' => 'tm-'.self::SECOND_ORDER_ID, 'status' => 'open', 'executed_quantity' => 0, 'fill_price' => null],
        ], $orders->all());
    }

    public function test_the_shipped_catalogue_rejects_an_order_for_demo_d_on_submission_and_never_fills_it(): void
    {
        $gateway = $this->gateway();

        $result = $gateway->submitOrder(self::submissionOf(self::FIRST_ORDER_ID, 'DEMO_D', 9));
        $commandBus = new CapturingCommandBus;
        $this->deliverBrokerReports($gateway, $commandBus);

        $this->assertEquals(new OrderRejection('The simulated broker rejects every order for this instrument.'), $result);
        $this->assertSame([], $commandBus->commands);
        $this->assertSame(['rejected', 0], array_values((array) DB::table('simulated_broker_orders')->sole(['status', 'executed_quantity'])));
    }

    public function test_the_shipped_catalogue_fills_an_order_for_demo_b_by_12_units_at_the_first_step_and_4_more_at_the_second(): void
    {
        $gateway = $this->gateway();
        $gateway->submitOrder(self::submissionOf(self::FIRST_ORDER_ID, 'DEMO_B', 28));
        $commandBus = new CapturingCommandBus;

        $this->deliverBrokerReports($gateway, $commandBus);
        $this->assertSame([12, 'open', '10.38'], self::simulatedOrder());
        $this->deliverBrokerReports($gateway, $commandBus);
        $this->assertSame([16, 'open', '10.38'], self::simulatedOrder());
        $this->deliverBrokerReports($gateway, $commandBus);

        $this->assertSame([16, 'open', '10.38'], self::simulatedOrder(), 'The remainder was expected to stay open.');
        $clientOrderId = ClientOrderId::of(new OrderId(self::FIRST_ORDER_ID));
        $this->assertEquals([
            new RecordOrderFillCommand($clientOrderId, ExecutedQuantity::of(12)),
            new RecordOrderFillCommand($clientOrderId, ExecutedQuantity::of(16)),
        ], $commandBus->commands);
    }

    public function test_the_shipped_catalogue_caps_each_fill_of_an_order_for_demo_b_so_that_at_least_one_unit_stays_open(): void
    {
        $gateway = $this->gateway();
        $gateway->submitOrder(self::submissionOf(self::FIRST_ORDER_ID, 'DEMO_B', 13));
        $commandBus = new CapturingCommandBus;

        $this->deliverBrokerReports($gateway, $commandBus);
        $this->assertSame([12, 'open', '10.38'], self::simulatedOrder());
        $this->deliverBrokerReports($gateway, $commandBus);

        $this->assertSame([12, 'open', '10.38'], self::simulatedOrder());
        $this->assertEquals([new RecordOrderFillCommand(ClientOrderId::of(new OrderId(self::FIRST_ORDER_ID)), ExecutedQuantity::of(12))], $commandBus->commands);
    }

    public function test_an_order_for_demo_b_that_fills_no_more_does_not_stop_the_step_from_filling_a_later_one(): void
    {
        $gateway = $this->gateway();
        $gateway->submitOrder(self::submissionOf(self::FIRST_ORDER_ID, 'DEMO_B', 13));
        $commandBus = new CapturingCommandBus;
        $this->deliverBrokerReports($gateway, $commandBus);
        $this->travel(1)->seconds();
        $gateway->submitOrder(self::submissionOf(self::SECOND_ORDER_ID, 'DEMO_B', 28));

        $this->deliverBrokerReports($gateway, $commandBus);

        $this->assertSame([12, 12], DB::table('simulated_broker_orders')->orderBy('accepted_at')->pluck('executed_quantity')->all());
    }

    public function test_the_shipped_catalogue_accepts_an_order_for_demo_f_loses_the_response_and_fills_it_completely_only_at_the_first_step_after_a_status_query_finds_it(): void
    {
        $gateway = $this->gateway();
        $clientOrderId = ClientOrderId::of(new OrderId(self::FIRST_ORDER_ID));

        $this->submitLosingTheResponse($gateway, self::FIRST_ORDER_ID);
        $commandBus = new CapturingCommandBus;
        $this->deliverBrokerReports($gateway, $commandBus);
        $this->deliverBrokerReports($gateway, $commandBus);
        $this->assertSame([0, 'open', null], self::simulatedOrder(), 'No fill was expected before a status query finds the order.');
        $this->assertSame([], $commandBus->commands);

        $this->assertEquals(StatusAtBroker::Open, $gateway->queryOrderStatus($clientOrderId)->status());
        $this->deliverBrokerReports($gateway, $commandBus);
        $this->deliverBrokerReports($gateway, $commandBus);

        $this->assertSame([12, 'filled', '10.38'], self::simulatedOrder());
        $this->assertEquals([new RecordOrderFillCommand($clientOrderId, ExecutedQuantity::of(12))], $commandBus->commands);
        $this->assertSame(1, DB::table('simulated_broker_orders')->where('client_order_id', 'tm-'.self::FIRST_ORDER_ID)->count());
    }

    public function test_a_status_query_for_an_order_the_simulated_broker_does_not_hold_does_not_let_another_order_for_demo_f_fill(): void
    {
        $gateway = $this->gateway();
        $this->submitLosingTheResponse($gateway, self::FIRST_ORDER_ID);

        $gateway->queryOrderStatus(ClientOrderId::of(new OrderId(self::SECOND_ORDER_ID)));
        $commandBus = new CapturingCommandBus;
        $this->deliverBrokerReports($gateway, $commandBus);

        $this->assertSame([0, 'open', null], self::simulatedOrder());
    }

    public function test_an_instrument_without_a_scripted_behavior_has_its_order_accepted_and_left_open(): void
    {
        $gateway = $this->simulatedBrokerWith([['symbol' => 'DEMO_A', 'exchange' => 'DEMO', 'quote_currency' => 'EUR', 'available' => true]]);

        $result = $gateway->submitOrder(self::submissionOf(self::FIRST_ORDER_ID));
        $commandBus = new CapturingCommandBus;
        $this->deliverBrokerReports($gateway, $commandBus);

        $this->assertInstanceOf(BrokerOrderId::class, $result);
        $this->assertSame([], $commandBus->commands);
        $this->assertSame([null, 'open', 0], array_values((array) DB::table('simulated_broker_orders')->sole(['behavior', 'status', 'executed_quantity'])));
    }

    public function test_the_shipped_catalogue_accepts_an_order_for_demo_c_and_never_fills_it(): void
    {
        $catalogue = config('trading.simulated_broker.instruments');
        $this->assertIsArray($catalogue);
        $demoC = array_values(array_filter($catalogue, fn (array $entry): bool => $entry['symbol'] === 'DEMO_C'));
        $gateway = $this->gateway();
        $commandBus = new CapturingCommandBus;

        $gateway->submitOrder(self::submissionOf(self::FIRST_ORDER_ID, 'DEMO_C', 7));
        $this->deliverBrokerReports($gateway, $commandBus);
        $this->deliverBrokerReports($gateway, $commandBus);

        $this->assertSame('never_fill', $demoC[0]['behavior'] ?? null);
        $this->assertSame([0, 'open', null], self::simulatedOrder());
        $this->assertSame([], $commandBus->commands);
    }

    /**
     * @return iterable<string, array{string, int, int, int}>
     */
    public static function endingsOfTheCatalogue(): iterable
    {
        yield 'DEMO_B, with the partial quantity' => ['DEMO_B', 30, 2, 16];
        yield 'DEMO_C, with quantity zero' => ['DEMO_C', 7, 2, 0];
    }

    #[DataProvider('endingsOfTheCatalogue')]
    public function test_the_shipped_catalogue_lets_an_order_for_the_instrument_expire_with_the_executed_quantity(string $symbol, int $quantity, int $stepsBeforeCancellation, int $executedQuantity): void
    {
        $gateway = $this->gateway();
        $commandBus = new CapturingCommandBus;
        $clientOrderId = ClientOrderId::of(new OrderId(self::FIRST_ORDER_ID));
        $gateway->submitOrder(self::submissionOf(self::FIRST_ORDER_ID, $symbol, $quantity));
        for ($step = 0; $step < $stepsBeforeCancellation; $step++) {
            $this->deliverBrokerReports($gateway, $commandBus);
        }

        $gateway->cancelOrder($clientOrderId);
        $this->deliverBrokerReports($gateway, $commandBus);
        $this->deliverBrokerReports($gateway, $commandBus);

        $this->assertSame([$executedQuantity, 'cancelled', $executedQuantity === 0 ? null : '10.38'], self::simulatedOrder());
        $confirmations = array_values(array_filter($commandBus->commands, fn (object $command): bool => $command instanceof RecordOrderCancellationCommand));
        $this->assertEquals([new RecordOrderCancellationCommand($clientOrderId, ExecutedQuantity::of($executedQuantity))], $confirmations, 'The cancellation was expected to be confirmed once.');
    }

    public function test_the_shipped_catalogue_fills_an_order_for_demo_e_by_5_units_at_the_first_step_and_cancels_the_remainder_on_its_own_at_the_second(): void
    {
        $gateway = $this->gateway();
        $commandBus = new CapturingCommandBus;
        $clientOrderId = ClientOrderId::of(new OrderId(self::FIRST_ORDER_ID));
        $gateway->submitOrder(self::submissionOf(self::FIRST_ORDER_ID, 'DEMO_E', 14));

        $this->deliverBrokerReports($gateway, $commandBus);
        $this->assertSame([5, 'open', '10.38'], self::simulatedOrder());
        $this->deliverBrokerReports($gateway, $commandBus);
        $this->assertSame([5, 'cancelled', '10.38'], self::simulatedOrder());
        $this->deliverBrokerReports($gateway, $commandBus);

        $this->assertEquals([
            new RecordOrderFillCommand($clientOrderId, ExecutedQuantity::of(5)),
            new RecordOrderCancellationByBrokerCommand($clientOrderId, ExecutedQuantity::of(5)),
        ], $commandBus->commands, 'The fill and the cancellation were expected to be delivered once each.');
    }

    public function test_an_order_for_demo_e_of_one_unit_is_never_filled_but_still_cancelled_by_the_broker_on_its_own(): void
    {
        $gateway = $this->gateway();
        $commandBus = new CapturingCommandBus;
        $clientOrderId = ClientOrderId::of(new OrderId(self::FIRST_ORDER_ID));
        $gateway->submitOrder(self::submissionOf(self::FIRST_ORDER_ID, 'DEMO_E', 1));

        $this->deliverBrokerReports($gateway, $commandBus);
        $this->deliverBrokerReports($gateway, $commandBus);

        $this->assertSame([0, 'cancelled', null], self::simulatedOrder());
        $this->assertEquals([new RecordOrderCancellationByBrokerCommand($clientOrderId, ExecutedQuantity::none())], $commandBus->commands);
    }

    public function test_a_cancellation_whose_confirmation_failed_is_confirmed_by_the_next_step_and_does_not_hold_up_the_other_confirmations(): void
    {
        $gateway = $this->gateway();
        $first = ClientOrderId::of(new OrderId(self::FIRST_ORDER_ID));
        $second = ClientOrderId::of(new OrderId(self::SECOND_ORDER_ID));
        $gateway->submitOrder(self::submissionOf(self::FIRST_ORDER_ID, 'DEMO_C', 7));
        $gateway->submitOrder(self::submissionOf(self::SECOND_ORDER_ID, 'DEMO_C', 7));
        $gateway->cancelOrder($first);
        $this->travel(1)->seconds();
        $gateway->cancelOrder($second);
        $commandBus = new CapturingCommandBus;
        $commandBus->failNextCommands(1);
        $log = Log::spy();

        $this->deliverBrokerReports($gateway, $commandBus);
        $this->assertEquals([new RecordOrderCancellationCommand($second, ExecutedQuantity::none())], $commandBus->commands, 'The confirmation that did not fail was expected to be delivered.');
        $this->deliverBrokerReports($gateway, $commandBus);

        $this->assertEquals([
            new RecordOrderCancellationCommand($second, ExecutedQuantity::none()),
            new RecordOrderCancellationCommand($first, ExecutedQuantity::none()),
        ], $commandBus->commands);
        $log->shouldHaveReceived('error')->withArgs(fn (string $message, array $context): bool => $message === 'The simulated broker could not confirm a cancellation. The next step confirms it again.'
            && $context['clientOrderId'] === 'tm-'.self::FIRST_ORDER_ID
            && is_string($context['brokerOrderId'])
            && $context['exception']->getMessage() === CapturingCommandBus::FAILURE)->once();
    }

    public function test_a_catalogue_entry_with_an_unknown_behavior_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The "behavior" of an entry in trading.simulated_broker.instruments must be one of: fill_completely, fill_partly, never_fill, reject, lose_submission_response, fill_partly_then_cancel.');

        $this->simulatedBrokerWith([['symbol' => 'DEMO_A', 'exchange' => 'DEMO', 'quote_currency' => 'EUR', 'available' => true, 'behavior' => 'DEMO_X']]);
    }

    public function test_repeating_the_scheduled_step_does_not_deliver_a_fill_twice(): void
    {
        $gateway = $this->gateway();
        $gateway->submitOrder(self::submissionOf(self::FIRST_ORDER_ID));
        $commandBus = new CapturingCommandBus;

        $this->deliverBrokerReports($gateway, $commandBus);
        $this->deliverBrokerReports($gateway, $commandBus);

        $this->assertCount(1, $commandBus->commands, 'The fill was expected to be delivered once.');
    }

    public function test_a_fill_whose_delivery_failed_is_delivered_by_the_next_step_and_does_not_hold_up_the_other_fills(): void
    {
        $gateway = $this->gateway();
        $gateway->submitOrder(self::submissionOf(self::FIRST_ORDER_ID));
        $gateway->submitOrder(self::submissionOf(self::SECOND_ORDER_ID));
        $commandBus = new CapturingCommandBus;
        $commandBus->failNextCommands(1);
        $log = Log::spy();

        $this->deliverBrokerReports($gateway, $commandBus);
        $this->assertCount(1, $commandBus->commands, 'The fill whose delivery did not fail was expected to be delivered.');
        $this->deliverBrokerReports($gateway, $commandBus);

        $this->assertEqualsCanonicalizing([
            new RecordOrderFillCommand(ClientOrderId::of(new OrderId(self::FIRST_ORDER_ID)), ExecutedQuantity::of(19)),
            new RecordOrderFillCommand(ClientOrderId::of(new OrderId(self::SECOND_ORDER_ID)), ExecutedQuantity::of(19)),
        ], $commandBus->commands);
        $log->shouldHaveReceived('error')->withArgs(fn (string $message, array $context): bool => $message === 'The simulated broker could not deliver a fill. The next step delivers it again.'
            && in_array($context['clientOrderId'], ['tm-'.self::FIRST_ORDER_ID, 'tm-'.self::SECOND_ORDER_ID], true)
            && is_string($context['brokerOrderId'])
            && $context['exception']->getMessage() === CapturingCommandBus::FAILURE)->once();
    }

    /**
     * Submits an order of 12 units for DEMO_F, whose submission response the simulated broker loses.
     */
    private function submitLosingTheResponse(BrokerGatewayInterface $gateway, string $orderId): void
    {
        try {
            $gateway->submitOrder(self::submissionOf($orderId, 'DEMO_F', 12));
            $this->fail('The response to the submission of an order for DEMO_F was expected to be lost.');
        } catch (BrokerUnavailableException $lost) {
            $this->assertSame('The response of the simulated broker to the submission was lost.', $lost->getMessage());
        }
    }

    /**
     * @return array{int, string, string|null} the executed quantity, the status, and the fill price of the only simulated order
     */
    private static function simulatedOrder(): array
    {
        /** @var object{executed_quantity: int, status: string, fill_price: string|null} $order */
        $order = DB::table('simulated_broker_orders')->sole(['executed_quantity', 'status', 'fill_price']);

        return [$order->executed_quantity, $order->status, $order->fill_price];
    }

    protected function gateway(): BrokerGatewayInterface
    {
        return $this->app->make(BrokerGatewayInterface::class);
    }

    protected function deliverBrokerReports(BrokerGatewayInterface $gateway, CommandBusInterface $commandBus): void
    {
        $this->app->instance(CommandBusInterface::class, $commandBus);
        $this->app->make(SimulatedBrokerStep::class)->advance();
    }

    /**
     * @param  array<mixed>  $catalogue
     */
    private function simulatedBrokerWith(array $catalogue): BrokerGatewayInterface
    {
        config(['trading.simulated_broker.instruments' => $catalogue]);

        return $this->app->make(BrokerGatewayInterface::class);
    }
}
