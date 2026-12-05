<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Application\Port;

/**
 * Runs a Trading command through its handler in one transaction. A command sent while another command is still running
 * is refused, so one command never runs inside another.
 */
interface CommandBusInterface
{
    /**
     * @template TResult
     *
     * @param  CommandInterface<TResult>  $command
     * @return TResult the handler's result
     */
    public function dispatch(CommandInterface $command): mixed;
}
