<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Infrastructure\InvestmentConfiguration\ReadModel;

use Illuminate\Database\Eloquent\Model;

/**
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

    protected $table = 'trading_investment_configurations';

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
