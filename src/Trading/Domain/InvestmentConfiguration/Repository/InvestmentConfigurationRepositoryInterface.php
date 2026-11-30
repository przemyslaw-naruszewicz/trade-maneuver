<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Domain\InvestmentConfiguration\Repository;

use TradeManeuver\Trading\Domain\InvestmentConfiguration\Exception\InvestmentConfigurationAlreadyExistsException;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\InvestmentConfiguration;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\Repository\Exception\InvestmentConfigurationChangedConcurrentlyException;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\Repository\Exception\InvestmentConfigurationDoesNotExistException;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\ValueObject\InvestmentConfigurationId;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\ValueObject\InvestmentConfigurationRef;

interface InvestmentConfigurationRepositoryInterface
{
    public function nextIdentity(): InvestmentConfigurationId;

    public function existsWithReference(InvestmentConfigurationRef $reference): bool;

    public function findByReference(InvestmentConfigurationRef $reference): ?InvestmentConfiguration;

    /**
     * Refuses a second investment configuration: this iteration has exactly one.
     *
     * @throws InvestmentConfigurationAlreadyExistsException
     */
    public function add(InvestmentConfiguration $investmentConfiguration): void;

    /**
     * @throws InvestmentConfigurationDoesNotExistException
     */
    public function get(InvestmentConfigurationId $id): InvestmentConfiguration;

    /**
     * Loads the investment configuration only while it is still at the version that an edit is based on.
     *
     * @throws InvestmentConfigurationChangedConcurrentlyException when it was saved after that version
     * @throws InvestmentConfigurationDoesNotExistException
     */
    public function getAtVersion(InvestmentConfigurationId $id, int $version): InvestmentConfiguration;

    /**
     * Saves an edit of a loaded investment configuration, in the caller's transaction.
     *
     * @throws InvestmentConfigurationChangedConcurrentlyException when another edit saved it after it was loaded
     * @throws InvestmentConfigurationDoesNotExistException
     */
    public function save(InvestmentConfiguration $investmentConfiguration): void;
}
