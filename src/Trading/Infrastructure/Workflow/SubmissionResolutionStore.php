<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Infrastructure\Workflow;

use DateTimeImmutable;
use Illuminate\Database\ConnectionInterface;
use TradeManeuver\Trading\Application\Workflow\SubmissionResolution\SubmissionResolutionBackoff;
use TradeManeuver\Trading\Application\Workflow\SubmissionResolution\SubmissionResolutionStoreInterface;
use TradeManeuver\Trading\Domain\Order\ValueObject\OrderId;

/**
 * One row per order whose resolution failed at least once. Each save commits on its own, outside any command's
 * transaction, and replaces the order's row; the scheduler runs one resolution at a time, so no two saves race.
 */
final readonly class SubmissionResolutionStore implements SubmissionResolutionStoreInterface
{
    private const string TABLE = 'trading_submission_resolutions';

    public function __construct(private ConnectionInterface $connection) {}

    public function backoffOf(OrderId $orderId): ?SubmissionResolutionBackoff
    {
        /** @var object{failed_resolutions: int, next_query_at: string}|null $row */
        $row = $this->connection->table(self::TABLE)->where('order_id', $orderId->toString())->first(['failed_resolutions', 'next_query_at']);
        if ($row === null) {
            return null;
        }

        return SubmissionResolutionBackoff::of($orderId, $row->failed_resolutions, new DateTimeImmutable($row->next_query_at));
    }

    public function save(SubmissionResolutionBackoff $backoff): void
    {
        $this->connection->table(self::TABLE)->upsert([
            'order_id' => $backoff->orderId->toString(),
            'failed_resolutions' => $backoff->failedResolutions,
            'next_query_at' => $backoff->nextQueryAt->format('Y-m-d H:i:s.uP'),
        ], ['order_id'], ['failed_resolutions', 'next_query_at']);
    }

    public function forget(OrderId $orderId): void
    {
        $this->connection->table(self::TABLE)->where('order_id', $orderId->toString())->delete();
    }
}
