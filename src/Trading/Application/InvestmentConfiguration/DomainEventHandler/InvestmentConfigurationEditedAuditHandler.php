<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Application\InvestmentConfiguration\DomainEventHandler;

use Psr\Log\LoggerInterface;
use TradeManeuver\Trading\Application\Audit\AuditContext;
use TradeManeuver\Trading\Application\Audit\AuditRecordDto;
use TradeManeuver\Trading\Application\Port\AuditTrailInterface;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\Event\InvestmentConfigurationEdited;

/**
 * Audits an edit of an investment configuration with one record for each changed setting, with its previous and its
 * new value, and logs the edit.
 */
final readonly class InvestmentConfigurationEditedAuditHandler
{
    public function __construct(
        private AuditTrailInterface $auditTrail,
        private LoggerInterface $logger,
    ) {}

    public function handle(InvestmentConfigurationEdited $event, AuditContext $context): void
    {
        if ($event->orderAmountChanged()) {
            $this->record($event, $context, [
                'field' => 'orderAmount',
                'previousValue' => $event->previousOrderAmount->amount(),
                'value' => $event->orderAmount->amount(),
                'currency' => $event->orderAmount->currency()->getCurrencyCode(),
            ]);
        }
        if ($event->limitPriceToleranceChanged()) {
            $this->record($event, $context, [
                'field' => 'limitPriceTolerance',
                'previousValue' => $event->previousLimitPriceTolerance->toString(),
                'value' => $event->limitPriceTolerance->toString(),
            ]);
        }
        if ($event->authorizedAnalyticsApplicationsChanged()) {
            $this->record($event, $context, [
                'field' => 'authorizedAnalyticsApplications',
                'previousValue' => $event->previousAuthorizedAnalyticsApplications->identifiers(),
                'value' => $event->authorizedAnalyticsApplications->identifiers(),
            ]);
        }
        $this->logger->info('The operator edited the investment configuration.', ['investmentConfigurationId' => $event->id->toString()]);
    }

    /**
     * @param  array<string, string|list<string>>  $values
     */
    private function record(InvestmentConfigurationEdited $event, AuditContext $context, array $values): void
    {
        $this->auditTrail->record(new AuditRecordDto($context->actor, $event->editedAt, 'investment_configuration', $event->id->toString(), 'edited', $values));
    }
}
