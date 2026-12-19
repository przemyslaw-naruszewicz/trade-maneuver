<?php

declare(strict_types=1);

// The registry of known analytics applications, supplied at deployment as a comma-separated list of entries
// `<source>:<RabbitMQ user>`: the identifier each one sends as `source` and the RabbitMQ user it publishes as, for
// example TRADING_ANALYTICS_APPLICATIONS=demo-analytics:demo-analytics,demo-research:demo-research-publisher.
$analyticsApplications = [];
foreach (explode(',', (string) env('TRADING_ANALYTICS_APPLICATIONS', '')) as $entry) {
    if (trim($entry) === '') {
        continue;
    }
    [$identifier, $rabbitMqUser] = array_pad(explode(':', $entry, 2), 2, '');
    $analyticsApplications[] = ['id' => trim($identifier), 'rabbitmq_user' => trim($rabbitMqUser)];
}

/**
 * The comma-separated entries of an environment variable, without blanks; an empty value has no entries.
 *
 * @return list<string>
 */
$listOf = static function (string $name, string $default): array {
    return preg_split('/\s*,\s*/', trim((string) env($name, $default)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
};

return [
    'analytics_applications' => $analyticsApplications,
    // Failed login attempts allowed per minute for the operator account, counted separately for each login step.
    'operator_login' => [
        'max_failed_attempts_per_minute' => (int) env('TRADING_OPERATOR_LOGIN_MAX_FAILED_ATTEMPTS_PER_MINUTE', 5),
    ],
    // The connection of Trade Maneuver's own RabbitMQ user; docker/rabbitmq holds the topology and the users.
    'rabbitmq' => [
        'host' => (string) env('RABBITMQ_HOST', 'rabbitmq'),
        'port' => (int) env('RABBITMQ_PORT', 5672),
        'vhost' => (string) env('RABBITMQ_VHOST', 'trade-maneuver'),
        'user' => (string) env('RABBITMQ_USER', 'trade-maneuver'),
        'password' => (string) env('RABBITMQ_PASSWORD', ''),
    ],
    // The catalogue of the simulated broker: fictional instruments on the fictional exchange DEMO, which has the MIC
    // format but is not a registered MIC. A symbol outside it is unknown to the simulated broker. The optional
    // `behavior` scripts how an accepted order for the instrument fills; without one, the order stays open.
    'simulated_broker' => [
        // How often the scheduler runs the simulated broker's step: 1, 2, 5, 10, 15, 20, 30, or 60 seconds.
        'step_interval_seconds' => (int) env('TRADING_SIMULATED_BROKER_STEP_INTERVAL_SECONDS', 5),
        'instruments' => [
            ['symbol' => 'DEMO_A', 'exchange' => 'DEMO', 'quote_currency' => 'EUR', 'available' => true, 'behavior' => 'fill_completely'],
            ['symbol' => 'DEMO_B', 'exchange' => 'DEMO', 'quote_currency' => 'EUR', 'available' => true, 'behavior' => 'fill_partly'],
            ['symbol' => 'DEMO_C', 'exchange' => 'DEMO', 'quote_currency' => 'EUR', 'available' => true, 'behavior' => 'never_fill'],
            ['symbol' => 'DEMO_D', 'exchange' => 'DEMO', 'quote_currency' => 'EUR', 'available' => true, 'behavior' => 'reject'],
            ['symbol' => 'DEMO_E', 'exchange' => 'DEMO', 'quote_currency' => 'EUR', 'available' => true, 'behavior' => 'fill_partly_then_cancel'],
            ['symbol' => 'DEMO_F', 'exchange' => 'DEMO', 'quote_currency' => 'EUR', 'available' => true, 'behavior' => 'lose_submission_response'],
            ['symbol' => 'DEMO_G', 'exchange' => 'DEMO', 'quote_currency' => 'USD', 'available' => true],
            ['symbol' => 'DEMO_H', 'exchange' => 'DEMO', 'quote_currency' => 'EUR', 'available' => false],
        ],
    ],
    // The scheduled step that resolves orders left submitting by an uncertain submission through status queries.
    'submission_resolution' => [
        // How often the scheduler runs the step: 1, 2, 5, 10, 15, 20, 30, or 60 seconds.
        'interval_seconds' => (int) env('TRADING_SUBMISSION_RESOLUTION_INTERVAL_SECONDS', 30),
        // How long an order is submitting before the step queries its status. It exceeds the 90-second timeout of the
        // queue worker that submits orders, so no query overtakes a submission still in progress.
        'grace_period_seconds' => (int) env('TRADING_SUBMISSION_RESOLUTION_GRACE_PERIOD_SECONDS', 120),
        // After each failed resolution the wait before the next query doubles, starting at the interval, up to this.
        'max_backoff_seconds' => (int) env('TRADING_SUBMISSION_RESOLUTION_MAX_BACKOFF_SECONDS', 900),
    ],
    'trading_session_calendar' => [
        // The calendar adapter, which must be selected explicitly: `static`, the static configuration below.
        'adapter' => env('TRADING_SESSION_CALENDAR'),
        // The regular trading sessions of each exchange by MIC: the trading days as ISO-8601 day numbers (1 is Monday,
        // 7 is Sunday), the opening time inclusive and the closing time exclusive as HH:MM in the exchange's time zone,
        // and the closed dates as YYYY-MM-DD. The environment can override each value; an empty list of trading days
        // means that no session opens.
        'exchanges' => [
            'DEMO' => [
                'trading_days' => $listOf('TRADING_SESSION_DEMO_TRADING_DAYS', '1,2,3,4,5'),
                'opens_at' => (string) env('TRADING_SESSION_DEMO_OPENS_AT', '09:00'),
                'closes_at' => (string) env('TRADING_SESSION_DEMO_CLOSES_AT', '17:30'),
                'time_zone' => (string) env('TRADING_SESSION_DEMO_TIME_ZONE', 'Europe/Warsaw'),
                'closed_dates' => $listOf('TRADING_SESSION_DEMO_CLOSED_DATES', ''),
            ],
        ],
    ],
];
