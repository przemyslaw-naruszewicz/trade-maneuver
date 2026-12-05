<?php

declare(strict_types=1);

namespace Tests\Feature\Trading\Order\Support;

use Illuminate\Support\Facades\DB;
use TradeManeuver\Trading\Application\Order\Command\ApproveOrder\ApproveOrderCommand;
use TradeManeuver\Trading\Application\Order\Command\RefuseOrder\RefuseOrderCommand;
use TradeManeuver\Trading\Application\Port\CommandBusInterface;

/**
 * Decides on the orders that OrdersAwaitingApproval stores, through the application commands, as the operator of
 * OperatorAccounts.
 */
trait OrderDecisions
{
    private function orderIdOf(string $symbol): string
    {
        $orderId = DB::table('trading_orders')->where('instrument_symbol', $symbol)->orderByDesc('created_at')->value('id');
        $this->assertIsString($orderId, sprintf('Expected an order of %s.', $symbol));

        return $orderId;
    }

    private function approveOrderOf(string $symbol, ?string $newLimitPrice = null): void
    {
        $this->app->make(CommandBusInterface::class)->dispatch(new ApproveOrderCommand(
            $this->orderIdOf($symbol),
            $this->operatorModel()->id,
            $newLimitPrice,
        ));
    }

    private function refuseOrderOf(string $symbol): void
    {
        $this->app->make(CommandBusInterface::class)->dispatch(new RefuseOrderCommand($this->orderIdOf($symbol), $this->operatorModel()->id));
    }
}
