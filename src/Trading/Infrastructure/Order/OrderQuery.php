<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Infrastructure\Order;

use DateTimeImmutable;
use Illuminate\Database\Eloquent\Builder;
use TradeManeuver\Trading\Application\Order\Query\Dto\OrderDto;
use TradeManeuver\Trading\Application\Order\Query\OrderQueryInterface;
use TradeManeuver\Trading\Domain\Order\Enum\OrderStatus;
use TradeManeuver\Trading\Domain\Order\Repository\Exception\OrderDoesNotExistException;
use TradeManeuver\Trading\Domain\Order\ValueObject\OrderId;
use TradeManeuver\Trading\Domain\TradeSignal\ValueObject\Mic;
use TradeManeuver\Trading\Domain\TradeSignal\ValueObject\TradeSignalId;
use TradeManeuver\Trading\Infrastructure\Order\ReadModel\OrderOverviewReadModel;

final class OrderQuery implements OrderQueryInterface
{
    private const string TIME_FORMAT = 'Y-m-d H:i:s.uP';

    public function get(OrderId $id): OrderDto
    {
        $order = OrderOverviewReadModel::query()->whereKey($id->toString())->first(['id', 'trade_signal_id', 'instrument_mic']);
        if ($order === null) {
            throw OrderDoesNotExistException::withId($id);
        }

        return self::dtoOf($order);
    }

    public function approved(): array
    {
        return self::dtosOf(OrderOverviewReadModel::query()
            ->where('status', OrderStatus::Approved->value)
            ->orderBy('valid_until')
            ->orderBy('id'));
    }

    public function submittingSince(DateTimeImmutable $startedBy): array
    {
        return self::dtosOf(OrderOverviewReadModel::query()
            ->where('status', OrderStatus::Submitting->value)
            ->where('submission_started_at', '<=', $startedBy->format(self::TIME_FORMAT))
            ->orderBy('submission_started_at')
            ->orderBy('id'));
    }

    public function withSignalValidityEndedAt(DateTimeImmutable $at): array
    {
        $orders = [];
        $ids = OrderOverviewReadModel::query()
            ->whereIn('status', [OrderStatus::AwaitingApproval, OrderStatus::Approved, OrderStatus::Open, OrderStatus::Cancelling])
            ->where('valid_until', '<=', $at->format(self::TIME_FORMAT))
            ->orderBy('valid_until')
            ->orderBy('id')
            ->pluck('id');
        foreach ($ids as $id) {
            $orders[] = new OrderId((string) $id);
        }

        return $orders;
    }

    public function cancellingWithSignalValidityLastingAt(DateTimeImmutable $at): array
    {
        $orders = [];
        $ids = OrderOverviewReadModel::query()
            ->where('status', OrderStatus::Cancelling)
            ->where('valid_until', '>', $at->format(self::TIME_FORMAT))
            ->orderBy('valid_until')
            ->orderBy('id')
            ->pluck('id');
        foreach ($ids as $id) {
            $orders[] = new OrderId((string) $id);
        }

        return $orders;
    }

    /**
     * @param  Builder<OrderOverviewReadModel>  $query
     * @return list<OrderDto>
     */
    private static function dtosOf(Builder $query): array
    {
        $orders = [];
        foreach ($query->get(['id', 'trade_signal_id', 'instrument_mic']) as $order) {
            $orders[] = self::dtoOf($order);
        }

        return $orders;
    }

    private static function dtoOf(OrderOverviewReadModel $order): OrderDto
    {
        return new OrderDto(new OrderId($order->id), new TradeSignalId($order->trade_signal_id), new Mic($order->instrument_mic));
    }
}
