<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Ui\Livewire;

use DateTimeZone;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;
use Psr\Clock\ClockInterface;
use TradeManeuver\Trading\Application\Order\Command\ApproveOrder\ApproveOrderCommand;
use TradeManeuver\Trading\Application\Order\Command\CancelOrder\CancelOrderCommand;
use TradeManeuver\Trading\Application\Order\Command\RefuseOrder\RefuseOrderCommand;
use TradeManeuver\Trading\Application\Order\Exception\OrderAlreadyDecidedException;
use TradeManeuver\Trading\Application\Order\Exception\OrderCancellationRefusedException;
use TradeManeuver\Trading\Application\Order\Exception\UnknownOrderException;
use TradeManeuver\Trading\Application\Port\CommandBusInterface;
use TradeManeuver\Trading\Application\Port\TradingSessionCalendarInterface;
use TradeManeuver\Trading\Domain\Order\Enum\OrderStatus;
use TradeManeuver\Trading\Domain\Order\Exception\ApprovalLeavesZeroQuantityException;
use TradeManeuver\Trading\Domain\Order\Exception\InvalidOrderValueException;
use TradeManeuver\Trading\Domain\Order\Exception\SignalValidityEndedException;
use TradeManeuver\Trading\Domain\TradeSignal\ValueObject\Mic;
use TradeManeuver\Trading\Infrastructure\Order\ReadModel\OrderOverviewReadModel;

/**
 * The orders screen: the orders awaiting approval with their approve and refuse forms, then the other non-terminal
 * orders, an approved or open one with its cancel confirmation, and the terminal ones. The open forms and confirmations
 * and what the operator typed in them are the component's state, so an update keeps them while the lists around them
 * change. An update closes the form of an order that lapsed because its
 * signal validity ended, and says so.
 */
#[Layout('trading.components.layouts.panel')]
#[Title('Orders')]
final class Orders extends Component
{
    use WithPagination;

    private const int TERMINAL_ORDERS_PER_PAGE = 10;

    private const string TERMINAL_ORDERS_PAGE = 'terminal';

    public const string ALREADY_DECIDED = 'This order was already decided in another tab, so nothing changed. The list below shows its current status.';

    public const string ORDER_LAPSED = 'Signal validity ended, so this order lapsed and your decision was not applied. The list below shows its current status.';

    public const string UNKNOWN_ORDER = 'This order does not exist, so nothing changed.';

    public const string SIGNAL_VALIDITY_ENDED = 'The signal validity of this order has ended, so it can no longer be approved. Nothing changed.';

    public const string CANCELLATION_REFUSED = 'This order can no longer be cancelled, so nothing changed. The list below shows its current status.';

    public const string CANCELLATION_SIGNAL_VALIDITY_ENDED = 'The signal validity of this order has ended, so it can no longer be cancelled. Nothing changed.';

    public const string ZERO_QUANTITY = 'This limit price leaves a quantity of zero, so the order stays awaiting approval. Enter a lower limit price.';

    public const string INVALID_LIMIT_PRICE = 'Enter a limit price greater than zero in the order currency, with at most two decimal places.';

    /** @var array<string, string> the new limit price typed in each open approve form, by order */
    public array $approvals = [];

    /** @var array<string, string> the note typed in each open refuse form, by order */
    public array $refusals = [];

    /** @var array<string, true> the orders whose cancel confirmation is open */
    public array $cancellations = [];

    /** The message about the last decision that changed nothing, if any. */
    public ?string $notice = null;

    public function openApproval(string $orderId): void
    {
        unset($this->refusals[$orderId]);
        $this->approvals[$orderId] = '';
        $this->notice = null;
    }

    public function openRefusal(string $orderId): void
    {
        unset($this->approvals[$orderId]);
        $this->refusals[$orderId] = '';
        $this->notice = null;
    }

    public function close(string $orderId): void
    {
        unset($this->approvals[$orderId], $this->refusals[$orderId], $this->cancellations[$orderId]);
        $this->resetErrorBag('approvals.'.$orderId);
    }

    public function approve(string $orderId, CommandBusInterface $commandBus): void
    {
        if (! array_key_exists($orderId, $this->approvals)) {
            return;
        }
        $this->resetErrorBag('approvals.'.$orderId);
        $newLimitPrice = trim($this->approvals[$orderId]);

        try {
            $commandBus->dispatch(new ApproveOrderCommand(
                $orderId,
                $this->operatorId(),
                $newLimitPrice === '' ? null : $newLimitPrice,
            ));
        } catch (ApprovalLeavesZeroQuantityException) {
            $this->addError('approvals.'.$orderId, self::ZERO_QUANTITY);

            return;
        } catch (InvalidOrderValueException) {
            $this->addError('approvals.'.$orderId, self::INVALID_LIMIT_PRICE);

            return;
        } catch (SignalValidityEndedException) {
            $this->notice = self::SIGNAL_VALIDITY_ENDED;
        } catch (OrderAlreadyDecidedException) {
            $this->notice = $this->alreadyDecidedNoticeOf($orderId);
        } catch (UnknownOrderException) {
            $this->notice = self::UNKNOWN_ORDER;
        }
        $this->close($orderId);
    }

    public function refuse(string $orderId, CommandBusInterface $commandBus): void
    {
        if (! array_key_exists($orderId, $this->refusals)) {
            return;
        }
        $note = trim($this->refusals[$orderId]);

        try {
            $commandBus->dispatch(new RefuseOrderCommand($orderId, $this->operatorId(), $note === '' ? null : $note));
        } catch (OrderAlreadyDecidedException) {
            $this->notice = $this->alreadyDecidedNoticeOf($orderId);
        } catch (UnknownOrderException) {
            $this->notice = self::UNKNOWN_ORDER;
        }
        $this->close($orderId);
    }

    public function openCancellation(string $orderId): void
    {
        $this->cancellations[$orderId] = true;
        $this->notice = null;
    }

    public function cancel(string $orderId, CommandBusInterface $commandBus): void
    {
        if (! array_key_exists($orderId, $this->cancellations)) {
            return;
        }

        try {
            $commandBus->dispatch(new CancelOrderCommand($orderId, $this->operatorId()));
        } catch (OrderCancellationRefusedException) {
            $this->notice = self::CANCELLATION_REFUSED;
        } catch (SignalValidityEndedException) {
            $this->notice = self::CANCELLATION_SIGNAL_VALIDITY_ENDED;
        } catch (UnknownOrderException) {
            $this->notice = self::UNKNOWN_ORDER;
        }
        $this->close($orderId);
    }

    public function render(ClockInterface $clock, TradingSessionCalendarInterface $tradingSessionCalendar): View
    {
        $this->closeFormsOfLapsedOrders();
        $now = $clock->now();
        // The time of this render is the time of the last successful update that the browser shows.
        $updatedAt = $now->setTimezone(new DateTimeZone('UTC'))->format('H:i:s');
        $awaitingApproval = [];
        foreach (OrderOverviewReadModel::awaitingApproval()->get() as $order) {
            $awaitingApproval[] = OrderAwaitingApprovalPresentation::of($order);
        }
        $otherNonTerminal = [];
        foreach (OrderOverviewReadModel::otherNonTerminal()->get() as $order) {
            $waitingForTradingSession = $order->status === OrderStatus::Approved->value
                && ! $tradingSessionCalendar->isOpen(new Mic($order->instrument_mic), $now);
            $otherNonTerminal[] = $waitingForTradingSession ? OrderRowPresentation::waitingForTradingSession($order) : OrderRowPresentation::of($order);
        }
        $terminalPage = OrderOverviewReadModel::terminal()->paginate(self::TERMINAL_ORDERS_PER_PAGE, pageName: self::TERMINAL_ORDERS_PAGE);
        $terminal = [];
        foreach ($terminalPage->items() as $order) {
            $terminal[] = OrderRowPresentation::of($order);
        }

        return view('trading.livewire.orders', [
            'orders' => $awaitingApproval,
            'otherNonTerminal' => $otherNonTerminal,
            'terminal' => $terminal,
            'terminalPage' => $terminalPage,
            'terminalPageName' => self::TERMINAL_ORDERS_PAGE,
            'updatedAt' => $updatedAt,
        ]);
    }

    private function closeFormsOfLapsedOrders(): void
    {
        // A form opened for an identity that is not an order's stays open until the decision says so.
        $withOpenForms = array_filter(array_keys($this->approvals + $this->refusals), Str::isUuid(...));
        $lapsed = OrderOverviewReadModel::query()
            ->whereIn('id', $withOpenForms)
            ->where('status', OrderStatus::Lapsed->value)
            ->pluck('id');
        foreach ($lapsed as $orderId) {
            $this->close((string) $orderId);
            $this->notice = self::ORDER_LAPSED;
        }
    }

    /**
     * The message about a decision on an order that is no longer awaiting approval: one that lapsed says so.
     */
    private function alreadyDecidedNoticeOf(string $orderId): string
    {
        $lapsed = OrderOverviewReadModel::query()->whereKey($orderId)->where('status', OrderStatus::Lapsed->value)->exists();

        return $lapsed ? self::ORDER_LAPSED : self::ALREADY_DECIDED;
    }

    private function operatorId(): string
    {
        return (string) auth()->id();
    }
}
