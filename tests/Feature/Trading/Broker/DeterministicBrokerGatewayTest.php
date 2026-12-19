<?php

declare(strict_types=1);

namespace Tests\Feature\Trading\Broker;

use Tests\Support\Trading\CapturingCommandBus;
use Tests\Support\Trading\DeterministicBrokerGateway;
use TradeManeuver\Trading\Application\Order\Command\RecordOrderCancellation\RecordOrderCancellationCommand;
use TradeManeuver\Trading\Application\Port\BrokerGatewayInterface;
use TradeManeuver\Trading\Application\Port\CommandBusInterface;
use TradeManeuver\Trading\Application\Port\Exception\BrokerUnavailableException;
use TradeManeuver\Trading\Domain\Order\ValueObject\ClientOrderId;
use TradeManeuver\Trading\Domain\Order\ValueObject\ExecutedQuantity;
use TradeManeuver\Trading\Domain\Order\ValueObject\OrderId;
use TradeManeuver\Trading\Domain\TradeSignal\ValueObject\Instrument;
use TradeManeuver\Trading\Domain\TradeSignal\ValueObject\Mic;

final class DeterministicBrokerGatewayTest extends BrokerGatewayContractTestCase
{
    public function test_a_scripted_timeout_fails_only_the_next_lookups(): void
    {
        $gateway = new DeterministicBrokerGateway;
        $gateway->listAvailable('DEMO_A', 'DEMO', 'EUR');
        $gateway->timeOutNextLookups(1);
        $instrument = new Instrument('DEMO_A', new Mic('DEMO'));

        try {
            $gateway->lookUpInstrument($instrument);
            $this->fail('The scripted lookup was expected to time out.');
        } catch (BrokerUnavailableException $exception) {
            $this->assertSame('The broker did not answer the instrument lookup in time.', $exception->getMessage());
        }
        $this->assertNotNull($gateway->lookUpInstrument($instrument));
    }

    public function test_a_scripted_timeout_fails_only_the_next_cancellation_requests_and_leaves_the_order_open(): void
    {
        $gateway = $this->gateway();
        $gateway->submitOrder(self::submissionOf(self::FIRST_ORDER_ID, 'DEMO_C', 7));
        $this->assertInstanceOf(DeterministicBrokerGateway::class, $gateway);
        $gateway->timeOutNextCancellations(1);
        $clientOrderId = ClientOrderId::of(new OrderId(self::FIRST_ORDER_ID));
        $commandBus = new CapturingCommandBus;

        try {
            $gateway->cancelOrder($clientOrderId);
            $this->fail('The scripted cancellation request was expected to time out.');
        } catch (BrokerUnavailableException $exception) {
            $this->assertSame('The broker did not answer the cancellation request in time.', $exception->getMessage());
        }
        $this->deliverBrokerReports($gateway, $commandBus);
        $this->assertSame([], $commandBus->commands, 'A request that timed out was expected to cancel nothing.');
        $gateway->cancelOrder($clientOrderId);
        $this->deliverBrokerReports($gateway, $commandBus);

        $this->assertEquals([new RecordOrderCancellationCommand($clientOrderId, ExecutedQuantity::none())], $commandBus->commands);
        $this->assertEquals([$clientOrderId, $clientOrderId], $gateway->cancellationRequests());
    }

    protected function gateway(): BrokerGatewayInterface
    {
        $gateway = new DeterministicBrokerGateway;
        $gateway->listAvailable('DEMO_A', 'DEMO', 'EUR');
        $gateway->listUnavailable('DEMO_H', 'DEMO', 'EUR');
        $gateway->fillCompletely('DEMO_A');
        $gateway->rejectOrders('DEMO_D');
        $gateway->fillInParts('DEMO_B', 12, 4);
        $gateway->fillPartlyThenCancelOnItsOwn('DEMO_E', 5);

        return $gateway;
    }

    protected function deliverBrokerReports(BrokerGatewayInterface $gateway, CommandBusInterface $commandBus): void
    {
        $this->assertInstanceOf(DeterministicBrokerGateway::class, $gateway);
        $gateway->confirmCancellations($commandBus);
        $gateway->deliverCancellationsOnItsOwn($commandBus);
        $gateway->deliverFills($commandBus);
    }
}
