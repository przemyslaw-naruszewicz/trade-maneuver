<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Infrastructure\Order\Eloquent;

use Illuminate\Database\Eloquent\Model;

/**
 * Decimals stay strings from PostgreSQL `numeric` columns, never floats. Times are read as PostgreSQL text.
 *
 * @property string $id
 * @property string $trade_signal_id
 * @property string $investment_configuration_id
 * @property string $status
 * @property string|null $broker_order_id
 * @property string $execution_progress
 * @property int $executed_quantity
 * @property string|null $cancellation_reason
 * @property string $direction
 * @property string $instrument_symbol
 * @property string $instrument_mic
 * @property string $limit_price
 * @property int $quantity
 * @property string $order_amount
 * @property string $limit_price_tolerance
 * @property string $currency
 * @property string $brokerage_account
 * @property string $created_at
 * @property string|null $submission_started_at
 * @property string|null $ended_at
 * @property int $version
 */
final class OrderModel extends Model
{
    public $incrementing = false;

    public $timestamps = false;

    protected $table = 'trading_orders';

    protected $keyType = 'string';
}
