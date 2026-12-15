<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Ui\Livewire;

use DateTimeImmutable;
use DateTimeZone;
use TradeManeuver\Trading\Domain\Order\Enum\ExecutionProgress;
use TradeManeuver\Trading\Domain\Order\Enum\OrderStatus;
use TradeManeuver\Trading\Infrastructure\Order\ReadModel\OrderOverviewReadModel;

/**
 * The display texts of an order in a table of the orders screen. Decimals are shown as PostgreSQL returns them, so no
 * value passes through `float`, and times are shown in UTC.
 */
final readonly class OrderRowPresentation
{
    private const string DATE_TIME = 'j M, H:i';

    private function __construct(
        public string $id,
        public string $instrumentSymbol,
        public string $instrumentMic,
        public string $status,
        public string $statusClass,
        // A note under the status, such as that an approved order waits for a trading session, or null.
        public ?string $statusNote,
        public string $executionProgress,
        // The width of the execution progress meter's fill, the executed share of the quantity in whole percent, or null
        // for an empty meter.
        public ?string $meterFillWidth,
        public string $limitPrice,
        public string $validUntil,
        public ?string $ended,
        // The browser marks the order when an update changes this value.
        public string $version,
    ) {}

    public static function of(OrderOverviewReadModel $order): self
    {
        return self::withStatusNote($order, null);
    }

    /**
     * An approved order whose exchange has no open trading session.
     */
    public static function waitingForTradingSession(OrderOverviewReadModel $order): self
    {
        return self::withStatusNote($order, 'Waiting for a trading session');
    }

    private static function withStatusNote(OrderOverviewReadModel $order, ?string $statusNote): self
    {
        [$statusLabel, $statusClass] = self::statusOf(OrderStatus::from($order->status));
        $progress = ExecutionProgress::from($order->execution_progress);

        return new self(
            $order->id,
            $order->instrument_symbol,
            $order->instrument_mic,
            $statusLabel,
            $statusClass,
            $statusNote,
            self::executionProgressOf($progress, $order->executed_quantity, $order->quantity),
            self::meterFillWidthOf($progress, $order->executed_quantity, $order->quantity),
            sprintf('%s %s', $order->limit_price, $order->currency),
            self::utc($order->valid_until),
            $order->ended_at === null ? null : self::utc($order->ended_at),
            sprintf('%s:%s:%d', $order->status, $order->execution_progress, $order->executed_quantity),
        );
    }

    /**
     * @return array{string, string} the status label and the CSS class of its glyph marker
     */
    private static function statusOf(OrderStatus $status): array
    {
        return match ($status) {
            OrderStatus::AwaitingApproval => ['Awaiting approval', 'status-awaiting-approval'],
            OrderStatus::Approved => ['Approved', 'status-approved'],
            OrderStatus::RefusedByOperator => ['Refused by the operator', 'status-refused'],
            OrderStatus::Submitting => ['Submitting', 'status-submitting'],
            OrderStatus::Open => ['Open', 'status-open'],
            OrderStatus::Cancelling => ['Cancelling', 'status-cancelling'],
            OrderStatus::Filled => ['Filled', 'status-filled'],
            OrderStatus::Expired => ['Expired', 'status-expired'],
            OrderStatus::Rejected => ['Rejected', 'status-rejected'],
            OrderStatus::Lapsed => ['Lapsed', 'status-lapsed'],
            OrderStatus::Cancelled => ['Cancelled', 'status-cancelled'],
        };
    }

    /**
     * The progress and the executed quantity of the order's quantity.
     */
    private static function executionProgressOf(ExecutionProgress $progress, int $executedQuantity, int $quantity): string
    {
        $label = match ($progress) {
            ExecutionProgress::None => 'None',
            ExecutionProgress::Partial => 'Partial',
            ExecutionProgress::Complete => 'Complete',
        };

        return sprintf('%s, %d of %d', $label, $executedQuantity, $quantity);
    }

    /**
     * The meter fills with the executed share of the quantity, rounded half up to whole percent in integers.
     */
    private static function meterFillWidthOf(ExecutionProgress $progress, int $executedQuantity, int $quantity): ?string
    {
        if ($progress === ExecutionProgress::None) {
            return null;
        }

        return sprintf('%d%%', intdiv(200 * $executedQuantity + $quantity, 2 * $quantity));
    }

    private static function utc(string $time): string
    {
        $utc = new DateTimeZone('UTC');

        return sprintf('%s UTC', new DateTimeImmutable($time, $utc)->setTimezone($utc)->format(self::DATE_TIME));
    }
}
