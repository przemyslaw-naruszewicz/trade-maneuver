<?php

declare(strict_types=1);

// A separate process with its own database connection: it edits the investment configuration with the identity given
// as the first argument, based on the version given as the second, to an order amount of 300.00 EUR. It prints
// `Edited`, or the short name of the exception that refused the edit.

use Illuminate\Contracts\Console\Kernel;
use TradeManeuver\Trading\Application\InvestmentConfiguration\Command\EditInvestmentConfiguration\EditInvestmentConfigurationCommand;
use TradeManeuver\Trading\Application\InvestmentConfiguration\Command\EditInvestmentConfiguration\EditInvestmentConfigurationCommandHandler;

$root = dirname(__DIR__, 5);
require $root.'/vendor/autoload.php';
$application = require $root.'/bootstrap/app.php';
$application->make(Kernel::class)->bootstrap();
config(['trading.analytics_applications' => [['id' => 'demo-analytics', 'rabbitmq_user' => 'demo-analytics']]]);

try {
    $application->make(EditInvestmentConfigurationCommandHandler::class)->handle(new EditInvestmentConfigurationCommand(
        $argv[1] ?? '',
        (int) ($argv[2] ?? 0),
        '019a5a6e-0000-7000-8000-0000000000d2',
        '300.00',
        '1.50',
        ['demo-analytics'],
    ));
    echo 'Edited';
} catch (Throwable $exception) {
    echo new ReflectionClass($exception)->getShortName();
}
