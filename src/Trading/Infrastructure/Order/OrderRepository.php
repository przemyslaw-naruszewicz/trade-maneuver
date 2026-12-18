<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Infrastructure\Order;

use DateTimeImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\ValueObject\BrokerageAccount;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\ValueObject\InvestmentConfigurationCurrency;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\ValueObject\InvestmentConfigurationId;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\ValueObject\LimitPriceTolerance;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\ValueObject\OrderAmount;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\ValueObject\OrderSettings;
use TradeManeuver\Trading\Domain\Order\Dto\OrderStateDto;
use TradeManeuver\Trading\Domain\Order\Enum\CancellationReason;
use TradeManeuver\Trading\Domain\Order\Enum\ExecutionProgress;
use TradeManeuver\Trading\Domain\Order\Enum\OrderDirection;
use TradeManeuver\Trading\Domain\Order\Enum\OrderStatus;
use TradeManeuver\Trading\Domain\Order\Exception\TradeSignalAlreadyHasAnOrderException;
use TradeManeuver\Trading\Domain\Order\Order;
use TradeManeuver\Trading\Domain\Order\Repository\Exception\OrderChangedConcurrentlyException;
use TradeManeuver\Trading\Domain\Order\Repository\Exception\OrderDoesNotExistException;
use TradeManeuver\Trading\Domain\Order\Repository\OrderRepositoryInterface;
use TradeManeuver\Trading\Domain\Order\ValueObject\BrokerOrderId;
use TradeManeuver\Trading\Domain\Order\ValueObject\ExecutedQuantity;
use TradeManeuver\Trading\Domain\Order\ValueObject\LimitPrice;
use TradeManeuver\Trading\Domain\Order\ValueObject\OrderId;
use TradeManeuver\Trading\Domain\Order\ValueObject\OrderQuantity;
use TradeManeuver\Trading\Domain\TradeSignal\ValueObject\Instrument;
use TradeManeuver\Trading\Domain\TradeSignal\ValueObject\Mic;
use TradeManeuver\Trading\Domain\TradeSignal\ValueObject\TradeSignalId;
use TradeManeuver\Trading\Infrastructure\Order\Eloquent\OrderModel;

/**
 * The unique index on the trade signal refuses a second order for it, also when two connections insert at once.
 * Saving is an optimistic version check: the update requires the version the order was loaded at, so of two
 * concurrent changes, such as two decisions or two fills, the one that saves second changes nothing.
 */
final class OrderRepository implements OrderRepositoryInterface
{
    private const string TIME_FORMAT = 'Y-m-d H:i:s.uP';

    private const string ONE_ORDER_PER_TRADE_SIGNAL = 'trading_orders_trade_signal_id_unique';

    public function nextIdentity(): OrderId
    {
        return new OrderId(Str::uuid7()->toString());
    }

    public function add(Order $order): void
    {
        $state = $order->state();

        $model = new OrderModel;
        $model->id = $order->id()->toString();
        $model->trade_signal_id = $state->tradeSignalId->toString();
        $model->investment_configuration_id = $state->investmentConfigurationId->toString();
        $model->status = $state->status->value;
        $model->broker_order_id = $state->brokerOrderId?->toString();
        $model->execution_progress = $state->executionProgress->value;
        $model->executed_quantity = $state->executedQuantity->units();
        $model->cancellation_reason = $state->cancellationReason?->value;
        $model->direction = $state->direction->value;
        $model->instrument_symbol = $state->instrument->symbol();
        $model->instrument_mic = $state->instrument->mic()->code();
        $model->limit_price = $state->limitPrice->amount();
        $model->quantity = $state->quantity->units();
        $model->order_amount = $state->settings->orderAmount->amount();
        $model->limit_price_tolerance = $state->settings->limitPriceTolerance->toString();
        $model->currency = $state->settings->currency->code();
        $model->brokerage_account = $state->settings->brokerageAccount->identifier();
        $model->created_at = $state->createdAt->format(self::TIME_FORMAT);
        $model->submission_started_at = $state->submissionStartedAt?->format(self::TIME_FORMAT);
        $model->ended_at = $state->endedAt?->format(self::TIME_FORMAT);
        $model->version = $state->version;

        try {
            $model->save();
        } catch (UniqueConstraintViolationException $exception) {
            if (! str_contains($exception->getMessage(), self::ONE_ORDER_PER_TRADE_SIGNAL)) {
                throw $exception;
            }

            throw TradeSignalAlreadyHasAnOrderException::forTradeSignal($state->tradeSignalId);
        }
    }

    public function get(OrderId $id): Order
    {
        $model = OrderModel::query()->find($id->toString());
        if ($model === null) {
            throw OrderDoesNotExistException::withId($id);
        }

        return Order::fromStoredState(
            new OrderId($model->id),
            new OrderStateDto(
                new TradeSignalId($model->trade_signal_id),
                new InvestmentConfigurationId($model->investment_configuration_id),
                OrderStatus::from($model->status),
                $model->broker_order_id === null ? null : new BrokerOrderId($model->broker_order_id),
                ExecutionProgress::from($model->execution_progress),
                ExecutedQuantity::of($model->executed_quantity),
                $model->cancellation_reason === null ? null : CancellationReason::from($model->cancellation_reason),
                OrderDirection::from($model->direction),
                new Instrument($model->instrument_symbol, new Mic($model->instrument_mic)),
                LimitPrice::of($model->limit_price, $model->currency),
                OrderQuantity::of($model->quantity),
                new OrderSettings(
                    OrderAmount::of($model->order_amount, $model->currency),
                    LimitPriceTolerance::fromPercentage($model->limit_price_tolerance),
                    InvestmentConfigurationCurrency::fromCode($model->currency),
                    new BrokerageAccount($model->brokerage_account),
                ),
                new DateTimeImmutable($model->created_at),
                $model->submission_started_at === null ? null : new DateTimeImmutable($model->submission_started_at),
                $model->ended_at === null ? null : new DateTimeImmutable($model->ended_at),
                $model->version,
            ),
        );
    }

    /**
     * Writes what a decision, the submission, execution, or the end of signal validity changes, only while the stored
     * version is still the loaded one, and increments it.
     */
    public function save(Order $order): void
    {
        $state = $order->state();
        $id = $order->id()->toString();

        $updated = OrderModel::query()->whereKey($id)->where('version', $state->version)->update([
            'status' => $state->status->value,
            'broker_order_id' => $state->brokerOrderId?->toString(),
            'execution_progress' => $state->executionProgress->value,
            'executed_quantity' => $state->executedQuantity->units(),
            'cancellation_reason' => $state->cancellationReason?->value,
            'limit_price' => $state->limitPrice->amount(),
            'quantity' => $state->quantity->units(),
            'submission_started_at' => $state->submissionStartedAt?->format(self::TIME_FORMAT),
            'ended_at' => $state->endedAt?->format(self::TIME_FORMAT),
            'version' => $state->version + 1,
        ]);
        if ($updated === 1) {
            return;
        }
        if (OrderModel::query()->whereKey($id)->exists()) {
            throw OrderChangedConcurrentlyException::withId($order->id(), $state->version);
        }

        throw OrderDoesNotExistException::withId($order->id());
    }
}
