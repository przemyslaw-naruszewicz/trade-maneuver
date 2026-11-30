<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Infrastructure\InvestmentConfiguration\ReadModel;

use Illuminate\Database\Eloquent\Model;

/**
 * The investment configuration with its version, for display (ADR-0004). It reads the view
 * `trading_investment_configuration_overview`, whose trigger refuses every write, so a write through this model,
 * including through its query builder, throws a `QueryException` and changes nothing. It loads no aggregate. Decimals
 * stay strings from PostgreSQL `numeric` columns.
 *
 * @property string $id
 * @property string $reference
 * @property string $currency
 * @property string $brokerage_account
 * @property string $order_amount
 * @property string $limit_price_tolerance
 * @property list<string> $authorized_analytics_applications
 * @property int $version
 */
final class InvestmentConfigurationOverviewReadModel extends Model
{
    public $incrementing = false;

    public $timestamps = false;

    protected $table = 'trading_investment_configuration_overview';

    protected $keyType = 'string';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'authorized_analytics_applications' => 'array',
        ];
    }
}
