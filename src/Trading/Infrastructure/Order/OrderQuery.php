<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Infrastructure\Order;

use DateTimeImmutable;
use TradeManeuver\Trading\Application\Order\Query\Dto\OrderDto;
use TradeManeuver\Trading\Application\Order\Query\OrderQueryInterface;
use TradeManeuver\Trading\Domain\Order\Enum\OrderStatus;
use TradeManeuver\Trading\Domain\Order\Repository\Exception\OrderDoesNotExistException;
use TradeManeuver\Trading\Domain\Order\ValueObject\OrderId;
use TradeManeuver\Trading\Domain\TradeSignal\ValueObject\Mic;
use TradeManeuver\Trading\Infrastructure\Order\ReadModel\OrderOverviewReadModel;

final class OrderQuery implements OrderQueryInterface
{
    public function get(OrderId $id): OrderDto
    {
        $exchange = OrderOverviewReadModel::query()->whereKey($id->toString())->value('instrument_mic');
        if (! is_string($exchange)) {
            throw OrderDoesNotExistException::withId($id);
        }

        return new OrderDto($id, new Mic($exchange));
    }

    public function approved(): array
    {
        $orders = [];
        $approved = OrderOverviewReadModel::query()
            ->where('status', OrderStatus::Approved->value)
            ->orderBy('valid_until')
            ->orderBy('id')
            ->get(['id', 'instrument_mic']);
        foreach ($approved as $order) {
            $orders[] = new OrderDto(new OrderId($order->id), new Mic($order->instrument_mic));
        }

        return $orders;
    }

    public function withSignalValidityEndedAt(DateTimeImmutable $at): array
    {
        $statuses = [OrderStatus::AwaitingApproval, OrderStatus::Approved, OrderStatus::Open, OrderStatus::Cancelling];
        $orders = [];
        $ids = OrderOverviewReadModel::query()
            ->whereIn('status', array_column($statuses, 'value'))
            ->where('valid_until', '<=', $at->format('Y-m-d H:i:s.uP'))
            ->orderBy('valid_until')
            ->orderBy('id')
            ->pluck('id');
        foreach ($ids as $id) {
            $orders[] = new OrderId((string) $id);
        }

        return $orders;
    }
}
