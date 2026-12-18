<?php

declare(strict_types=1);

namespace Tests\Feature\Trading\TradeSignal;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
use Tests\Unit\Trading\Support\TestDomainEventRecorder;
use Tests\Unit\Trading\TradeSignal\Support\TradeSignalBuilder;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\ValueObject\AnalyticsApplicationId;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\ValueObject\InvestmentConfigurationRef;
use TradeManeuver\Trading\Domain\Order\Enum\OrderStatus;
use TradeManeuver\Trading\Domain\Order\ValueObject\ExecutedQuantity;
use TradeManeuver\Trading\Domain\TradeSignal\Enum\Direction;
use TradeManeuver\Trading\Domain\TradeSignal\Exception\InvalidTradeSignalStateException;
use TradeManeuver\Trading\Domain\TradeSignal\Repository\Exception\TradeSignalDoesNotExistException;
use TradeManeuver\Trading\Domain\TradeSignal\Repository\TradeSignalRepositoryInterface;
use TradeManeuver\Trading\Domain\TradeSignal\TradeSignal;
use TradeManeuver\Trading\Domain\TradeSignal\ValueObject\Confidence;
use TradeManeuver\Trading\Domain\TradeSignal\ValueObject\Horizon;
use TradeManeuver\Trading\Domain\TradeSignal\ValueObject\Instrument;
use TradeManeuver\Trading\Domain\TradeSignal\ValueObject\Mic;
use TradeManeuver\Trading\Domain\TradeSignal\ValueObject\ReferencePrice;
use TradeManeuver\Trading\Domain\TradeSignal\ValueObject\SignalOutcomeId;
use TradeManeuver\Trading\Domain\TradeSignal\ValueObject\TradeSignalContent;
use TradeManeuver\Trading\Domain\TradeSignal\ValueObject\TradeSignalId;
use TradeManeuver\Trading\Domain\TradeSignal\ValueObject\UtcTimestamp;

final class TradeSignalRepositoryTest extends TestCase
{
    use RefreshDatabase;

    // Twenty significant digits: a conversion through float would change the last ones.
    private const string REFERENCE_PRICE = '123456789012.34567891';

    public function test_a_received_trade_signal_round_trips_with_its_exact_content(): void
    {
        $repository = $this->app->make(TradeSignalRepositoryInterface::class);
        $received = TradeSignalBuilder::received();

        $repository->add($received);
        $reloaded = $repository->get($received->id());

        $this->assertEquals($received->state(), $reloaded->state());
        $this->assertTrue($reloaded->awaitsEvaluation());
        $row = DB::table('trading_trade_signals')->sole();
        $this->assertSame('0.85', $row->confidence);
        $this->assertSame('12.50', $row->reference_price_amount);
        $this->assertSame('1.5', $row->expected_move_min);
        $this->assertSame('4.0', $row->expected_move_max);
        $this->assertSame('2026-11-20', $row->horizon_at);
    }

    public function test_decimals_keep_every_digit_and_optional_content_stays_empty(): void
    {
        $repository = $this->app->make(TradeSignalRepositoryInterface::class);
        $received = TradeSignal::receive(
            new TradeSignalId(TradeSignalBuilder::ID),
            new AnalyticsApplicationId('demo-analytics'),
            new TradeSignalContent(
                UtcTimestamp::fromString('2026-11-07T09:00:00.123456Z'),
                new InvestmentConfigurationRef('demo-investment'),
                new Instrument('DEMO_A', new Mic('DEMO')),
                Direction::Short,
                Confidence::of('0.123456789012345678901234567890'),
                Horizon::of(null, '2026-11-20'),
                null,
                ReferencePrice::of(self::REFERENCE_PRICE, 'EUR', '2026-11-07T08:59:00Z'),
                UtcTimestamp::fromString('2026-11-10T16:00:00Z'),
            ),
            new \DateTimeImmutable(TradeSignalBuilder::RECEIVED_AT),
            new TestDomainEventRecorder,
        );

        $repository->add($received);
        $reloaded = $repository->get($received->id());

        $this->assertEquals($received->state(), $reloaded->state());
        $row = DB::table('trading_trade_signals')->sole();
        $this->assertSame(self::REFERENCE_PRICE, $row->reference_price_amount);
        $this->assertNull($row->expected_move_min);
        $this->assertNull($row->horizon_sessions);
    }

    public function test_a_rejected_trade_signal_round_trips_with_its_signal_outcome(): void
    {
        $repository = $this->app->make(TradeSignalRepositoryInterface::class);
        $rejected = TradeSignalBuilder::rejected();

        $repository->add($rejected);
        $reloaded = $repository->get($rejected->id());

        $this->assertEquals($rejected->state(), $reloaded->state());
        $this->assertEquals($rejected->outcome(), $reloaded->outcome());
        $row = DB::table('trading_trade_signals')->sole();
        $this->assertSame('SignalRejected', $row->outcome);
        $this->assertNull($row->issued_at);
    }

    public function test_a_declined_trade_signal_is_saved_with_its_reason_and_round_trips_with_its_content(): void
    {
        $repository = $this->app->make(TradeSignalRepositoryInterface::class);
        $repository->add(TradeSignalBuilder::received(Direction::Short));
        $declined = $repository->getLocked(new TradeSignalId(TradeSignalBuilder::ID));
        $declined->evaluateValidityAndDirection(new SignalOutcomeId(TradeSignalBuilder::OUTCOME_ID), new \DateTimeImmutable('2026-11-09T10:00:00.5Z'), new TestDomainEventRecorder);

        $repository->save($declined);
        $reloaded = $repository->get($declined->id());

        $this->assertEquals($declined->state(), $reloaded->state());
        $row = DB::table('trading_trade_signals')->sole();
        $this->assertSame('SignalDeclined', $row->outcome);
        $this->assertSame('UnsupportedDirection', $row->outcome_reason);
        $this->assertSame(TradeSignalBuilder::OUTCOME_ID, $row->outcome_id);
        $this->assertSame('2026-11-09 10:00:00.5+00', $row->outcome_occurred_at);
        $this->assertNull($row->outcome_violations);
        $this->assertNull($row->outcome_executed_quantity);
        $this->assertSame('short', $row->direction);
    }

    public function test_a_trade_signal_ended_by_an_order_fill_is_saved_with_the_executed_quantity_and_round_trips(): void
    {
        $repository = $this->app->make(TradeSignalRepositoryInterface::class);
        $repository->add(TradeSignalBuilder::received());
        $filled = $repository->getLocked(new TradeSignalId(TradeSignalBuilder::ID));
        $filled->endAfterOrder(OrderStatus::Filled, ExecutedQuantity::of(19), new SignalOutcomeId(TradeSignalBuilder::OUTCOME_ID), new \DateTimeImmutable('2026-11-09T11:05:00.5Z'), new TestDomainEventRecorder);

        $repository->save($filled);
        $reloaded = $repository->get($filled->id());

        $this->assertEquals($filled->state(), $reloaded->state());
        $row = DB::table('trading_trade_signals')->sole();
        $this->assertSame('OrderFilled', $row->outcome);
        $this->assertSame(19, $row->outcome_executed_quantity);
        $this->assertNull($row->outcome_reason);
        $this->assertNull($row->outcome_violations);
    }

    public function test_a_trade_signal_ended_by_an_order_expiry_is_saved_with_the_executed_quantity_and_round_trips(): void
    {
        $repository = $this->app->make(TradeSignalRepositoryInterface::class);
        $repository->add(TradeSignalBuilder::received());
        $expired = $repository->getLocked(new TradeSignalId(TradeSignalBuilder::ID));
        $expired->endAfterOrder(OrderStatus::Expired, ExecutedQuantity::of(16), new SignalOutcomeId(TradeSignalBuilder::OUTCOME_ID), new \DateTimeImmutable('2026-11-10T16:00:05.5Z'), new TestDomainEventRecorder);

        $repository->save($expired);
        $reloaded = $repository->get($expired->id());

        $this->assertEquals($expired->state(), $reloaded->state());
        $row = DB::table('trading_trade_signals')->sole();
        $this->assertSame('OrderExpired', $row->outcome);
        $this->assertSame(16, $row->outcome_executed_quantity);
        $this->assertNull($row->outcome_reason);
    }

    public function test_a_trade_signal_ended_by_an_order_cancellation_is_saved_with_the_executed_quantity_and_round_trips(): void
    {
        $repository = $this->app->make(TradeSignalRepositoryInterface::class);
        $repository->add(TradeSignalBuilder::received());
        $cancelled = $repository->getLocked(new TradeSignalId(TradeSignalBuilder::ID));
        $cancelled->endAfterOrder(OrderStatus::Cancelled, ExecutedQuantity::of(5), new SignalOutcomeId(TradeSignalBuilder::OUTCOME_ID), new \DateTimeImmutable('2026-11-09T11:02:00.5Z'), new TestDomainEventRecorder);

        $repository->save($cancelled);
        $reloaded = $repository->get($cancelled->id());

        $this->assertEquals($cancelled->state(), $reloaded->state());
        $row = DB::table('trading_trade_signals')->sole();
        $this->assertSame('OrderCancelled', $row->outcome);
        $this->assertSame(5, $row->outcome_executed_quantity);
        $this->assertNull($row->outcome_reason);
    }

    public function test_a_trade_signal_ended_by_an_order_rejection_is_saved_without_an_executed_quantity_and_round_trips(): void
    {
        $repository = $this->app->make(TradeSignalRepositoryInterface::class);
        $repository->add(TradeSignalBuilder::received());
        $rejected = $repository->getLocked(new TradeSignalId(TradeSignalBuilder::ID));
        $rejected->endAfterOrder(OrderStatus::Rejected, ExecutedQuantity::none(), new SignalOutcomeId(TradeSignalBuilder::OUTCOME_ID), new \DateTimeImmutable('2026-11-09T11:05:00.5Z'), new TestDomainEventRecorder);

        $repository->save($rejected);
        $reloaded = $repository->get($rejected->id());

        $this->assertEquals($rejected->state(), $reloaded->state());
        $row = DB::table('trading_trade_signals')->sole();
        $this->assertSame('OrderRejected', $row->outcome);
        $this->assertNull($row->outcome_executed_quantity);
        $this->assertNull($row->outcome_reason);
        $this->assertNull($row->outcome_violations);
    }

    public function test_saving_a_trade_signal_without_an_outcome_keeps_it_awaiting_evaluation(): void
    {
        $repository = $this->app->make(TradeSignalRepositoryInterface::class);
        $received = TradeSignalBuilder::received();
        $repository->add($received);

        $repository->save($repository->getLocked($received->id()));

        $this->assertEquals($received->state(), $repository->get($received->id())->state());
        $this->assertNull(DB::table('trading_trade_signals')->sole()->outcome_reason);
    }

    public function test_saving_or_locking_an_unknown_trade_signal_fails(): void
    {
        $repository = $this->app->make(TradeSignalRepositoryInterface::class);
        $unknown = new TradeSignalId(TradeSignalBuilder::ID);

        try {
            $repository->save(TradeSignalBuilder::received());
            $this->fail('Saving an unknown trade signal was expected to fail.');
        } catch (TradeSignalDoesNotExistException $exception) {
            $this->assertEquals(TradeSignalDoesNotExistException::withId($unknown), $exception);
        }
        $this->expectExceptionObject(TradeSignalDoesNotExistException::withId($unknown));

        $repository->getLocked($unknown);
    }

    public function test_a_stored_outcome_of_an_unknown_type_is_refused(): void
    {
        $repository = $this->app->make(TradeSignalRepositoryInterface::class);
        $repository->add(TradeSignalBuilder::rejected());
        DB::table('trading_trade_signals')->update(['outcome' => 'UnknownOutcome']);

        $this->expectException(\ValueError::class);

        $repository->get(new TradeSignalId(TradeSignalBuilder::ID));
    }

    public function test_reading_a_trade_signal_stored_with_a_signal_decline_and_no_content_fails(): void
    {
        $repository = $this->app->make(TradeSignalRepositoryInterface::class);
        $repository->add(TradeSignalBuilder::rejected());
        DB::table('trading_trade_signals')->update(['outcome' => 'SignalDeclined', 'outcome_reason' => 'SignalExpired', 'outcome_violations' => null]);

        $this->expectException(InvalidTradeSignalStateException::class);

        $repository->get(new TradeSignalId(TradeSignalBuilder::ID));
    }

    public function test_the_database_refuses_a_second_trade_signal_with_the_same_id(): void
    {
        $repository = $this->app->make(TradeSignalRepositoryInterface::class);
        $repository->add(TradeSignalBuilder::received());

        $this->expectException(UniqueConstraintViolationException::class);

        $repository->add(TradeSignalBuilder::rejected());
    }

    public function test_getting_an_unknown_trade_signal_fails(): void
    {
        $this->expectExceptionObject(TradeSignalDoesNotExistException::withId(new TradeSignalId(TradeSignalBuilder::ID)));

        $this->app->make(TradeSignalRepositoryInterface::class)->get(new TradeSignalId(TradeSignalBuilder::ID));
    }

    public function test_outcome_identities_are_new_uuids(): void
    {
        $repository = $this->app->make(TradeSignalRepositoryInterface::class);

        $this->assertNotSame($repository->nextOutcomeIdentity()->toString(), $repository->nextOutcomeIdentity()->toString());
    }
}
