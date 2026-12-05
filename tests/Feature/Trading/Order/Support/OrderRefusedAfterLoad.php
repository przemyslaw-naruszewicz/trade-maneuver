<?php

declare(strict_types=1);

namespace Tests\Feature\Trading\Order\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use RuntimeException;
use TradeManeuver\Trading\Domain\Order\Order;
use TradeManeuver\Trading\Domain\Order\Repository\OrderRepositoryInterface;
use TradeManeuver\Trading\Domain\Order\ValueObject\OrderId;

/**
 * An order repository after whose load a separate process, with its own connection, refuses the order and commits,
 * as a second tab does. The decision that loaded the order then saves a stale version.
 */
final readonly class OrderRefusedAfterLoad implements OrderRepositoryInterface
{
    public function __construct(
        private OrderRepositoryInterface $orders,
        private string $operatorId,
    ) {}

    public function nextIdentity(): OrderId
    {
        return $this->orders->nextIdentity();
    }

    public function add(Order $order): void
    {
        $this->orders->add($order);
    }

    public function get(OrderId $id): Order
    {
        $order = $this->orders->get($id);
        $refusal = Process::path(base_path())
            ->env([
                'APP_ENV' => 'testing',
                'DB_CONNECTION' => 'pgsql',
                'DB_DATABASE' => (string) DB::connection()->getDatabaseName(),
            ])
            ->timeout(60)
            ->run([PHP_BINARY, 'tests/Feature/Trading/Order/Support/decide-order.php', $id->toString(), $this->operatorId]);
        if ($refusal->output() !== 'Refused') {
            throw new RuntimeException('The concurrent refusal failed: '.$refusal->output().$refusal->errorOutput());
        }

        return $order;
    }

    public function save(Order $order): void
    {
        $this->orders->save($order);
    }
}
