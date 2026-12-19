<?php

declare(strict_types=1);

namespace Tests\Feature\Trading\Order\Support;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use RuntimeException;
use TradeManeuver\Trading\Domain\Order\Order;
use TradeManeuver\Trading\Domain\Order\Repository\OrderRepositoryInterface;
use TradeManeuver\Trading\Domain\Order\ValueObject\OrderId;

/**
 * An order repository whose first load is followed by another operation on the same order in a separate process, which
 * commits before the caller decides on the order it loaded: the operator's cancellation or the start of the submission.
 */
final class OrderChangedConcurrentlyAfterLoad implements OrderRepositoryInterface
{
    private bool $changed = false;

    public function __construct(
        private readonly OrderRepositoryInterface $orders,
        private readonly string $operation,
        private readonly string $operatorId,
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
        if (! $this->changed) {
            $this->changed = true;
            $this->changeConcurrently($id);
        }

        return $order;
    }

    public function save(Order $order): void
    {
        $this->orders->save($order);
    }

    private function changeConcurrently(OrderId $id): void
    {
        $change = Process::path(base_path())
            ->env([
                'APP_ENV' => 'testing',
                'DB_CONNECTION' => 'pgsql',
                'DB_DATABASE' => (string) DB::connection()->getDatabaseName(),
            ])
            ->timeout(60)
            ->run([PHP_BINARY, 'tests/Feature/Trading/Order/Support/change-order.php', $this->operation, $id->toString(), $this->operatorId, CarbonImmutable::now()->toIso8601ZuluString('microsecond')]);
        if ($change->output() !== 'Done') {
            throw new RuntimeException('The concurrent operation failed: '.$change->output().$change->errorOutput());
        }
    }
}
