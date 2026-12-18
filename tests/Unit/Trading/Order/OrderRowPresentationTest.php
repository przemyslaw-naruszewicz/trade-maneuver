<?php

declare(strict_types=1);

namespace Tests\Unit\Trading\Order;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TradeManeuver\Trading\Infrastructure\Order\ReadModel\OrderOverviewReadModel;
use TradeManeuver\Trading\Ui\Livewire\OrderRowPresentation;

/**
 * How the tables of the orders screen word an order's status, its execution progress, and its times.
 */
final class OrderRowPresentationTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function statuses(): iterable
    {
        yield 'awaiting approval' => ['awaiting_approval', 'Awaiting approval', 'status-awaiting-approval'];
        yield 'approved' => ['approved', 'Approved', 'status-approved'];
        yield 'refused by the operator' => ['refused_by_operator', 'Refused by the operator', 'status-refused'];
        yield 'submitting' => ['submitting', 'Submitting', 'status-submitting'];
        yield 'open' => ['open', 'Open', 'status-open'];
        yield 'cancelling' => ['cancelling', 'Cancelling', 'status-cancelling'];
        yield 'filled' => ['filled', 'Filled', 'status-filled'];
        yield 'expired' => ['expired', 'Expired', 'status-expired'];
        yield 'rejected' => ['rejected', 'Rejected', 'status-rejected'];
        yield 'lapsed' => ['lapsed', 'Lapsed', 'status-lapsed'];
        yield 'cancelled' => ['cancelled', 'Cancelled', 'status-cancelled'];
    }

    #[DataProvider('statuses')]
    public function test_each_status_has_its_label_and_its_glyph_class(string $status, string $label, string $class): void
    {
        $presentation = OrderRowPresentation::of($this->order(['status' => $status]));

        $this->assertSame($label, $presentation->status);
        $this->assertSame($class, $presentation->statusClass);
    }

    public function test_an_order_waiting_for_a_trading_session_has_a_note_under_its_status(): void
    {
        $this->assertSame('Waiting for a trading session', OrderRowPresentation::waitingForTradingSession($this->order(['status' => 'approved']))->statusNote);
        $this->assertNull(OrderRowPresentation::of($this->order(['status' => 'approved']))->statusNote);
    }

    public function test_a_submitting_order_has_the_time_its_submission_started_in_utc_under_its_status(): void
    {
        $presentation = OrderRowPresentation::of($this->order(['status' => 'submitting', 'submission_started_at' => '2026-11-09 14:01:48.75+01']));

        $this->assertSame('Since 13:01:48 UTC', $presentation->statusNote);
    }

    public function test_an_order_no_longer_submitting_has_no_note_with_the_time_its_submission_started(): void
    {
        $this->assertNull(OrderRowPresentation::of($this->order(['status' => 'open', 'submission_started_at' => '2026-11-09 13:01:48+00']))->statusNote);
    }

    public function test_the_row_shows_the_execution_progress_the_limit_price_and_the_times_in_utc(): void
    {
        $presentation = OrderRowPresentation::of($this->order(['ended_at' => '2026-11-09 12:05:00.25+01']));

        $this->assertSame('None, 0 of 18', $presentation->executionProgress);
        $this->assertNull($presentation->meterFillWidth, 'An order with no executed units has an empty meter.');
        $this->assertSame('11.05 EUR', $presentation->limitPrice);
        $this->assertSame('10 Nov, 17:00 UTC', $presentation->validUntil);
        $this->assertSame('9 Nov, 11:05 UTC', $presentation->ended);
        $this->assertSame('approved:none:0', $presentation->version);
    }

    public function test_a_filled_order_shows_its_complete_execution_progress_with_a_full_meter(): void
    {
        $presentation = OrderRowPresentation::of($this->order(['status' => 'filled', 'quantity' => 19, 'execution_progress' => 'complete', 'executed_quantity' => 19]));

        $this->assertSame('Complete, 19 of 19', $presentation->executionProgress);
        $this->assertSame('100%', $presentation->meterFillWidth);
        $this->assertSame('filled:complete:19', $presentation->version);
    }

    /**
     * @return iterable<string, array{int, int, string}>
     */
    public static function partialExecutions(): iterable
    {
        yield '12 of 28' => [12, 28, '43%'];
        yield '16 of 30' => [16, 30, '53%'];
        yield '5 of 14' => [5, 14, '36%'];
        yield 'half of 2, rounded up' => [1, 2, '50%'];
        yield '1 of 8, rounded half up' => [1, 8, '13%'];
    }

    #[DataProvider('partialExecutions')]
    public function test_a_partly_filled_order_shows_its_partial_execution_progress_with_the_executed_share_in_the_meter(int $executedQuantity, int $quantity, string $width): void
    {
        $presentation = OrderRowPresentation::of($this->order(['status' => 'open', 'quantity' => $quantity, 'execution_progress' => 'partial', 'executed_quantity' => $executedQuantity]));

        $this->assertSame(sprintf('Partial, %d of %d', $executedQuantity, $quantity), $presentation->executionProgress);
        $this->assertSame($width, $presentation->meterFillWidth);
    }

    public function test_a_further_partial_fill_changes_the_version_that_marks_the_order_as_changed(): void
    {
        $before = OrderRowPresentation::of($this->order(['status' => 'open', 'quantity' => 28, 'execution_progress' => 'partial', 'executed_quantity' => 12]));
        $after = OrderRowPresentation::of($this->order(['status' => 'open', 'quantity' => 28, 'execution_progress' => 'partial', 'executed_quantity' => 16]));

        $this->assertNotSame($before->version, $after->version);
    }

    public function test_an_order_that_has_not_ended_has_no_end_time(): void
    {
        $this->assertNull(OrderRowPresentation::of($this->order())->ended);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function order(array $overrides = []): OrderOverviewReadModel
    {
        $order = new OrderOverviewReadModel;
        $order->setRawAttributes([
            'id' => '019a5a6e-0000-7000-8000-0000000000c1',
            'status' => 'approved',
            'limit_price' => '11.05',
            'currency' => 'EUR',
            'quantity' => 18,
            'order_amount' => '200.00',
            'execution_progress' => 'none',
            'executed_quantity' => 0,
            'instrument_symbol' => 'DEMO_A',
            'instrument_mic' => 'DEMO',
            'valid_until' => '2026-11-10 17:00:00+00',
            'ended_at' => null,
            'submission_started_at' => null,
            ...$overrides,
        ]);

        return $order;
    }
}
