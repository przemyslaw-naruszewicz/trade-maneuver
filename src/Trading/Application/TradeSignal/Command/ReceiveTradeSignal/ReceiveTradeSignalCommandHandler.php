<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Application\TradeSignal\Command\ReceiveTradeSignal;

use TradeManeuver\Trading\Application\Audit\AuditRecordDto;
use TradeManeuver\Trading\Application\Inbox\InboxDelivery;
use TradeManeuver\Trading\Application\Inbox\InboxEntryDto;
use TradeManeuver\Trading\Application\IntegrationEvent\SignalOutcomeIntegrationEvent;
use TradeManeuver\Trading\Application\Port\AuditTrailInterface;
use TradeManeuver\Trading\Application\Port\DomainEventBusInterface;
use TradeManeuver\Trading\Application\Port\InboxInterface;
use TradeManeuver\Trading\Application\Port\IntegrationEventPublisherInterface;
use TradeManeuver\Trading\Application\Port\TradeSignalEvaluationQueueInterface;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\Repository\InvestmentConfigurationRepositoryInterface;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\ValueObject\AnalyticsApplicationId;
use TradeManeuver\Trading\Domain\TradeSignal\Repository\TradeSignalRepositoryInterface;
use TradeManeuver\Trading\Domain\TradeSignal\TradeSignal;
use TradeManeuver\Trading\Domain\TradeSignal\ValueObject\ContractViolation;
use TradeManeuver\Trading\Domain\TradeSignal\ValueObject\ContractViolations;
use TradeManeuver\Trading\Domain\TradeSignal\ValueObject\TradeSignalContent;

/**
 * Receives a checked trade signal message. Its inbox entry, the trade signal, and the work of the trade signal's
 * domain event handlers commit in the command's transaction, so a redelivery never repeats processing. An accepted
 * trade signal's evaluation is queued in the same transaction. The handler itself audits the inbox facts that no
 * domain event records: a duplicate delivery with the signal outcome it publishes again, and a conflicting duplicate.
 */
final readonly class ReceiveTradeSignalCommandHandler
{
    public const string CONSUMER = 'trading.trade-signal-intake';

    private const string ENTITY_TYPE = 'trade_signal';

    public function __construct(
        private TradeSignalRepositoryInterface $tradeSignals,
        private InvestmentConfigurationRepositoryInterface $investmentConfigurations,
        private InboxInterface $inbox,
        private IntegrationEventPublisherInterface $integrationEventPublisher,
        private AuditTrailInterface $auditTrail,
        private DomainEventBusInterface $domainEventBus,
        private TradeSignalEvaluationQueueInterface $evaluationQueue,
    ) {}

    public function handle(ReceiveTradeSignalCommand $command): InboxDelivery
    {
        $message = $command->message;
        $delivery = $this->inbox->register(new InboxEntryDto(self::CONSUMER, $command->id->toString(), $message->fingerprint(), $message->body(), $command->receivedAt));
        match ($delivery) {
            InboxDelivery::First => $this->process($command),
            InboxDelivery::Duplicate => $this->redeliver($command),
            InboxDelivery::ConflictingDuplicate => $this->recordAudit($command, 'conflicting_duplicate', $message->metadata()),
        };

        return $delivery;
    }

    private function process(ReceiveTradeSignalCommand $command): void
    {
        $tradeSignal = $this->tradeSignalOf($command);
        $this->tradeSignals->add($tradeSignal);
        $this->domainEventBus->dispatch($command->auditContext(), ...$tradeSignal->releaseEvents());
        if ($tradeSignal->awaitsEvaluation()) {
            $this->evaluationQueue->enqueue($command->id);
        }
    }

    private function tradeSignalOf(ReceiveTradeSignalCommand $command): TradeSignal
    {
        $content = (new TradeSignalContentTranslator)->translate($command->message->fields() ?? []);
        $violations = $content instanceof TradeSignalContent ? $this->authorizationViolations($content, $command->source) : $content;
        if ($violations !== null) {
            return TradeSignal::reject($command->id, $command->source, $violations, $this->tradeSignals->nextOutcomeIdentity(), $command->receivedAt);
        }

        return TradeSignal::receive($command->id, $command->source, $content, $command->receivedAt);
    }

    private function authorizationViolations(TradeSignalContent $content, AnalyticsApplicationId $source): ?ContractViolations
    {
        $investmentConfiguration = $this->investmentConfigurations->findByReference($content->investmentConfigurationRef);
        if ($investmentConfiguration === null) {
            return ContractViolations::of(new ContractViolation('investmentConfigurationRef', 'The investment configuration is unknown.'));
        }
        if (! $investmentConfiguration->authorizes($source)) {
            return ContractViolations::of(new ContractViolation('source', 'The analytics application is not authorized for the investment configuration.'));
        }

        return null;
    }

    private function redeliver(ReceiveTradeSignalCommand $command): void
    {
        $outcome = $this->tradeSignals->get($command->id)->outcome();
        $this->recordAudit($command, 'duplicate_delivered', [
            ...$command->message->metadata(),
            'outcomeId' => $outcome?->id->toString() ?? '',
        ]);
        if ($outcome !== null) {
            $this->integrationEventPublisher->publish(SignalOutcomeIntegrationEvent::of($command->id, $outcome, $command->source));
        }
    }

    /**
     * @param  array<string, string|list<string>>  $values
     */
    private function recordAudit(ReceiveTradeSignalCommand $command, string $action, array $values): void
    {
        $this->auditTrail->record(new AuditRecordDto(
            $command->auditContext()->actor,
            $command->receivedAt,
            self::ENTITY_TYPE,
            $command->id->toString(),
            $action,
            $values,
        ));
    }
}
