<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Infrastructure\Messaging\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use TradeManeuver\Trading\Application\Workflow\SignalValidityEnd\SignalValidityEndOrchestrator;
use TradeManeuver\Trading\Domain\Order\ValueObject\ClientOrderId;

/**
 * Requests the cancellation of one order the operator cancelled while it was open. The job is queued on the `database`
 * connection in the cancellation's transaction, so it commits or rolls back with it. A request the broker does not
 * confirm leaves the order cancelling, and the time event "signal validity ends" requests its cancellation again.
 */
final class RequestOrderCancellationJob implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly string $clientOrderId)
    {
        $this->onConnection('database');
    }

    public function handle(SignalValidityEndOrchestrator $orchestrator): void
    {
        $orchestrator->requestCancellation(ClientOrderId::fromString($this->clientOrderId));
    }
}
