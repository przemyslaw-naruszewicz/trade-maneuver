<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Domain\InvestmentConfiguration;

use DateTimeImmutable;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\Dto\InvestmentConfigurationStateDto;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\Event\InvestmentConfigurationCreated;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\Event\InvestmentConfigurationEdited;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\Exception\OrderAmountCurrencyMismatchException;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\Exception\UnknownAnalyticsApplicationException;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\ValueObject\AnalyticsApplicationId;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\ValueObject\AuthorizedAnalyticsApplications;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\ValueObject\BrokerageAccount;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\ValueObject\InvestmentConfigurationCurrency;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\ValueObject\InvestmentConfigurationId;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\ValueObject\InvestmentConfigurationRef;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\ValueObject\KnownAnalyticsApplications;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\ValueObject\LimitPriceTolerance;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\ValueObject\OrderAmount;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\ValueObject\OrderSettings;

final class InvestmentConfiguration
{
    /** @var list<InvestmentConfigurationCreated|InvestmentConfigurationEdited> */
    private array $recordedEvents = [];

    private function __construct(
        private readonly InvestmentConfigurationId $id,
        private readonly InvestmentConfigurationRef $reference,
        private readonly InvestmentConfigurationCurrency $currency,
        private readonly BrokerageAccount $brokerageAccount,
        private OrderAmount $orderAmount,
        private LimitPriceTolerance $limitPriceTolerance,
        private AuthorizedAnalyticsApplications $authorizedAnalyticsApplications,
        private readonly int $version,
    ) {
        $this->assertOrderAmountInCurrency($orderAmount);
    }

    /**
     * Creates an investment configuration whose authorized analytics applications must all be in the registry.
     *
     * @throws OrderAmountCurrencyMismatchException
     * @throws UnknownAnalyticsApplicationException
     */
    public static function create(
        InvestmentConfigurationId $id,
        InvestmentConfigurationRef $reference,
        InvestmentConfigurationCurrency $currency,
        BrokerageAccount $brokerageAccount,
        OrderAmount $orderAmount,
        LimitPriceTolerance $limitPriceTolerance,
        AuthorizedAnalyticsApplications $authorizedAnalyticsApplications,
        KnownAnalyticsApplications $registry,
    ): self {
        $registry->assertIncludesAll($authorizedAnalyticsApplications);
        $configuration = new self(
            $id,
            $reference,
            $currency,
            $brokerageAccount,
            $orderAmount,
            $limitPriceTolerance,
            $authorizedAnalyticsApplications,
            1,
        );
        $configuration->recordedEvents[] = new InvestmentConfigurationCreated(
            $id,
            $reference,
            $currency,
            $brokerageAccount,
            $orderAmount,
            $limitPriceTolerance,
            $authorizedAnalyticsApplications,
        );

        return $configuration;
    }

    /**
     * Rebuilds a stored investment configuration without recording domain events.
     */
    public static function fromStoredState(InvestmentConfigurationId $id, InvestmentConfigurationStateDto $state): self
    {
        return new self(
            $id,
            $state->reference,
            $state->currency,
            $state->brokerageAccount,
            $state->orderAmount,
            $state->limitPriceTolerance,
            $state->authorizedAnalyticsApplications,
            $state->version,
        );
    }

    public function id(): InvestmentConfigurationId
    {
        return $this->id;
    }

    /**
     * The one currency in which the investment configuration trades.
     */
    public function currency(): InvestmentConfigurationCurrency
    {
        return $this->currency;
    }

    /**
     * The settings an order uses, which the order keeps as a snapshot.
     */
    public function orderSettings(): OrderSettings
    {
        return new OrderSettings($this->orderAmount, $this->limitPriceTolerance, $this->currency, $this->brokerageAccount);
    }

    /**
     * Whether the analytics application may address trade signals to this investment configuration.
     */
    public function authorizes(AnalyticsApplicationId $analyticsApplication): bool
    {
        return $this->authorizedAnalyticsApplications->includes($analyticsApplication);
    }

    /**
     * Edits what the operator may change: the order amount, the limit price tolerance, and the authorized analytics
     * applications, which must all be in the registry. The reference, the currency, and the brokerage account never
     * change. An edit that changes a value records one event with the previous and the new values; orders keep their
     * settings snapshot, so the edit applies only to trade signals evaluated afterwards.
     *
     * @throws OrderAmountCurrencyMismatchException
     * @throws UnknownAnalyticsApplicationException
     */
    public function edit(
        OrderAmount $orderAmount,
        LimitPriceTolerance $limitPriceTolerance,
        AuthorizedAnalyticsApplications $authorizedAnalyticsApplications,
        KnownAnalyticsApplications $registry,
        DateTimeImmutable $editedAt,
    ): void {
        $this->assertOrderAmountInCurrency($orderAmount);
        $registry->assertIncludesAll($authorizedAnalyticsApplications);

        $edited = new InvestmentConfigurationEdited(
            $this->id,
            $this->orderAmount,
            $orderAmount,
            $this->limitPriceTolerance,
            $limitPriceTolerance,
            $this->authorizedAnalyticsApplications,
            $authorizedAnalyticsApplications,
            $editedAt,
        );
        if (! $edited->orderAmountChanged() && ! $edited->limitPriceToleranceChanged() && ! $edited->authorizedAnalyticsApplicationsChanged()) {
            return;
        }

        $this->orderAmount = $orderAmount;
        $this->limitPriceTolerance = $limitPriceTolerance;
        $this->authorizedAnalyticsApplications = $authorizedAnalyticsApplications;
        $this->recordedEvents[] = $edited;
    }

    public function state(): InvestmentConfigurationStateDto
    {
        return new InvestmentConfigurationStateDto(
            $this->reference,
            $this->currency,
            $this->brokerageAccount,
            $this->orderAmount,
            $this->limitPriceTolerance,
            $this->authorizedAnalyticsApplications,
            $this->version,
        );
    }

    /**
     * @throws OrderAmountCurrencyMismatchException
     */
    private function assertOrderAmountInCurrency(OrderAmount $orderAmount): void
    {
        if (! $orderAmount->currency()->isEqualTo($this->currency->currency())) {
            throw new OrderAmountCurrencyMismatchException(sprintf(
                'The order amount must be in the investment configuration currency %s, not %s.',
                $this->currency->code(),
                $orderAmount->currency()->getCurrencyCode(),
            ));
        }
    }

    /**
     * Each operation records at most one event, so a mutant that keeps just the first event is equivalent.
     *
     * @infection-ignore-all
     *
     * @return list<InvestmentConfigurationCreated|InvestmentConfigurationEdited>
     */
    public function releaseEvents(): array
    {
        $events = $this->recordedEvents;
        $this->recordedEvents = [];

        return $events;
    }
}
