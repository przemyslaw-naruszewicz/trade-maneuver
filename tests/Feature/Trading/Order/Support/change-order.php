<?php

declare(strict_types=1);

// A separate process with its own database connection and the clock set to the time given as the fourth argument: it
// cancels the order with the identity given as the second argument, as the operator with the identity given as the
// third, when the first argument is `cancel`, or starts its submission when it is `start-submission`. It prints `Done`,
// or the short name of the exception that refused the operation.

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use TradeManeuver\Trading\Application\Order\Command\CancelOrder\CancelOrderCommand;
use TradeManeuver\Trading\Application\Order\Command\StartOrderSubmission\StartOrderSubmissionCommand;
use TradeManeuver\Trading\Application\Port\CommandBusInterface;
use TradeManeuver\Trading\Domain\Order\ValueObject\OrderId;

$root = dirname(__DIR__, 5);
require $root.'/vendor/autoload.php';
$application = require $root.'/bootstrap/app.php';
$application->make(Kernel::class)->bootstrap();
CarbonImmutable::setTestNow($argv[4] ?? null);

try {
    $application->make(CommandBusInterface::class)->dispatch(($argv[1] ?? '') === 'cancel'
        ? new CancelOrderCommand($argv[2] ?? '', $argv[3] ?? '')
        : new StartOrderSubmissionCommand(new OrderId($argv[2] ?? '')));
    echo 'Done';
} catch (Throwable $exception) {
    echo new ReflectionClass($exception)->getShortName();
}
