<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Application\Workflow\TradeSignalIntake;

use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use TradeManeuver\Trading\Application\Inbox\InboxDelivery;
use TradeManeuver\Trading\Application\Port\AnalyticsApplicationRegistryInterface;
use TradeManeuver\Trading\Application\Port\CommandBusInterface;
use TradeManeuver\Trading\Application\TradeSignal\Command\ReceiveTradeSignal\ReceiveTradeSignalCommand;
use TradeManeuver\Trading\Application\TradeSignal\Command\ReceiveTradeSignal\TradeSignalMessage;
use TradeManeuver\Trading\Application\TradeSignal\Command\SetAsideTradeSignalMessage\SetAsideTradeSignalMessageCommand;

/**
 * The intake of trade signals at the application boundary. It checks that a delivered `tm.trade-signal.v1` message
 * has a valid id and comes from a known analytics application through the publisher identity registered for it. A
 * message that passes is received with its source as the actor; any other message is set aside with its publisher as
 * the actor. Each of the two commands runs in a transaction of its own, and the intake logs a message it cannot
 * process after that transaction commits.
 */
final readonly class TradeSignalIntakeOrchestrator
{
    public function __construct(
        private CommandBusInterface $commandBus,
        private AnalyticsApplicationRegistryInterface $analyticsApplicationRegistry,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {}

    /**
     * @param  string|null  $publisherIdentity  the authenticated identity of the publisher, the RabbitMQ user given by
     *                                          the AMQP `user_id` property, or null when the delivery carries none
     */
    public function receive(string $body, ?string $publisherIdentity): TradeSignalIntakeResult
    {
        $message = TradeSignalMessage::fromBody($body);
        $receivedAt = $this->clock->now();

        $id = $message->id();
        if ($id === null) {
            return $this->setAside(new SetAsideTradeSignalMessageCommand($message, $publisherIdentity, 'The message has no valid id.', $receivedAt));
        }
        $source = $message->source();
        if ($source === null || ! $this->analyticsApplicationRegistry->isKnown($source)) {
            return $this->setAside(new SetAsideTradeSignalMessageCommand($message, $publisherIdentity, 'The source is not a known analytics application.', $receivedAt));
        }
        if ($publisherIdentity === null || ! $this->analyticsApplicationRegistry->publishesAs($source, $publisherIdentity)) {
            return $this->setAside(new SetAsideTradeSignalMessageCommand($message, $publisherIdentity, 'The publisher identity is not the one registered for the source.', $receivedAt));
        }

        $delivery = $this->commandBus->dispatch(new ReceiveTradeSignalCommand($id, $source, $message, $receivedAt));
        if ($delivery === InboxDelivery::ConflictingDuplicate) {
            $this->logger->warning('A trade signal message reuses an id with different content and is set aside.', $message->metadata());

            return TradeSignalIntakeResult::NotProcessable;
        }

        return TradeSignalIntakeResult::Accepted;
    }

    private function setAside(SetAsideTradeSignalMessageCommand $command): TradeSignalIntakeResult
    {
        $this->commandBus->dispatch($command);
        $this->logger->warning('A trade signal message cannot be processed and is set aside.', $command->metadata());

        return TradeSignalIntakeResult::NotProcessable;
    }
}
