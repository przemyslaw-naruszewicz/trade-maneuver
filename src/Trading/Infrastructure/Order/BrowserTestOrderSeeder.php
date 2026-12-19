<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Infrastructure\Order;

use Carbon\FactoryImmutable;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Container\Container;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;
use Psr\Clock\ClockInterface;
use RuntimeException;
use TradeManeuver\Trading\Application\InvestmentConfiguration\Command\CreateInvestmentConfiguration\CreateInvestmentConfigurationCommand;
use TradeManeuver\Trading\Application\Order\Command\ApproveOrder\ApproveOrderCommand;
use TradeManeuver\Trading\Application\Order\Command\CancelOrder\CancelOrderCommand;
use TradeManeuver\Trading\Application\Order\Command\RefuseOrder\RefuseOrderCommand;
use TradeManeuver\Trading\Application\Port\CommandBusInterface;
use TradeManeuver\Trading\Application\Port\TradingSessionCalendarInterface;
use TradeManeuver\Trading\Application\TradeSignal\Command\RecordSignalOutcome\RecordSignalOutcomeCommand;
use TradeManeuver\Trading\Application\Workflow\OrderSubmission\OrderSubmissionOrchestrator;
use TradeManeuver\Trading\Application\Workflow\SignalValidityEnd\SignalValidityEndOrchestrator;
use TradeManeuver\Trading\Application\Workflow\TradeSignalEvaluation\TradeSignalEvaluationOrchestrator;
use TradeManeuver\Trading\Application\Workflow\TradeSignalIntake\TradeSignalIntakeOrchestrator;
use TradeManeuver\Trading\Application\Workflow\TradeSignalIntake\TradeSignalIntakeResult;
use TradeManeuver\Trading\Domain\Order\ValueObject\OrderId;
use TradeManeuver\Trading\Domain\TradeSignal\ValueObject\Mic;
use TradeManeuver\Trading\Domain\TradeSignal\ValueObject\TradeSignalId;
use TradeManeuver\Trading\Infrastructure\Broker\SimulatedBrokerStep;
use TradeManeuver\Trading\Infrastructure\Operator\BrowserTestOperatorSeeder;
use TradeManeuver\Trading\Infrastructure\Operator\Eloquent\OperatorModel;
use TradeManeuver\Trading\Infrastructure\Order\Eloquent\OrderModel;

/**
 * Creates the data of the orders mockup for the browser tests through the application's use cases: the investment
 * configuration, the orders awaiting approval of three long trade signals of the demo analytics application, the
 * orders of two further trade signals that the browser-test operator approves and refuses, the orders of three more
 * that the operator approves and the simulated broker fills completely, rejects, and fills partly, an order that the
 * simulated broker never fills, an order whose submission response the simulated broker loses, so that it stays
 * submitting, two orders whose signal validity ends a minute after seeding: one lapses and one expires, an order that
 * the operator cancels while it is open, so that it stays cancelling, and one that the simulated broker cancels on its
 * own. bin/e2e runs it on the e2e database after the browser-test operator account. The signal validity of every
 * other order ends long after a test run, in the order of the mockup. The e2e environment has no open trading session,
 * so the approved DEMO_A order waits for one, and the seeder submits the orders that reach the simulated broker
 * through an open calendar of its own.
 */
final class BrowserTestOrderSeeder extends Seeder
{
    private const string ANALYTICS_APPLICATION = 'demo-analytics';

    private const string INVESTMENT_CONFIGURATION = 'demo-eur';

    /**
     * The trade signals of the orders in orders.html, with the time from seeding until their validity ends. A horizon
     * date is given as the time from seeding, so that it never lies in the past.
     *
     * @var list<array{symbol: string, confidence: string, horizon: array{sessions: int}|array{dateIn: string}, expectedMove: array{min: string, max: string}|null, referencePrice: string, validFor: string}>
     */
    private const array TRADE_SIGNALS = [
        ['symbol' => 'DEMO_A', 'confidence' => '0.72', 'horizon' => ['sessions' => 5], 'expectedMove' => ['min' => '2.00', 'max' => '4.00'], 'referencePrice' => '10.40', 'validFor' => '+12 hours'],
        ['symbol' => 'DEMO_B', 'confidence' => '0.64', 'horizon' => ['sessions' => 10], 'expectedMove' => ['min' => '1.50', 'max' => '3.00'], 'referencePrice' => '6.20', 'validFor' => '+1 day'],
        ['symbol' => 'DEMO_C', 'confidence' => '0.58', 'horizon' => ['dateIn' => '+3 weeks'], 'expectedMove' => null, 'referencePrice' => '24.80', 'validFor' => '+3 days'],
    ];

    /**
     * The trade signal of the approved order in orders.html, whose limit price the operator changes to 11.05 EUR.
     *
     * @var array{symbol: string, confidence: string, horizon: array{sessions: int}, expectedMove: null, referencePrice: string, validFor: string}
     */
    private const array APPROVED_TRADE_SIGNAL = ['symbol' => 'DEMO_A', 'confidence' => '0.70', 'horizon' => ['sessions' => 5], 'expectedMove' => null, 'referencePrice' => '10.90', 'validFor' => '+2 days'];

    private const string APPROVED_LIMIT_PRICE = '11.05';

    /**
     * The trade signal of the refused order in orders.html.
     *
     * @var array{symbol: string, confidence: string, horizon: array{sessions: int}, expectedMove: null, referencePrice: string, validFor: string}
     */
    private const array REFUSED_TRADE_SIGNAL = ['symbol' => 'DEMO_C', 'confidence' => '0.55', 'horizon' => ['sessions' => 5], 'expectedMove' => null, 'referencePrice' => '23.99', 'validFor' => '+2 days'];

    /**
     * The trade signal of the filled order in orders.html, whose limit price the operator changes to 10.38 EUR, for 19
     * units. The simulated broker fills every order for DEMO_A completely.
     *
     * @var array{symbol: string, confidence: string, horizon: array{sessions: int}, expectedMove: null, referencePrice: string, validFor: string}
     */
    private const array FILLED_TRADE_SIGNAL = ['symbol' => 'DEMO_A', 'confidence' => '0.68', 'horizon' => ['sessions' => 5], 'expectedMove' => null, 'referencePrice' => '10.30', 'validFor' => '+2 days'];

    private const string FILLED_LIMIT_PRICE = '10.38';

    /**
     * The trade signal of the rejected order in orders.html, whose limit price the operator changes to 21.30 EUR, for
     * 9 units. The simulated broker rejects every order for DEMO_D.
     *
     * @var array{symbol: string, confidence: string, horizon: array{sessions: int}, expectedMove: null, referencePrice: string, validFor: string}
     */
    private const array REJECTED_TRADE_SIGNAL = ['symbol' => 'DEMO_D', 'confidence' => '0.61', 'horizon' => ['sessions' => 5], 'expectedMove' => null, 'referencePrice' => '21.20', 'validFor' => '+2 days'];

    private const string REJECTED_LIMIT_PRICE = '21.30';

    /**
     * The trade signal of the open DEMO_B order in orders.html, whose limit price the operator changes to 7.12 EUR,
     * for 28 units. The simulated broker fills 12 units of every order for DEMO_B at its first step.
     *
     * @var array{symbol: string, confidence: string, horizon: array{sessions: int}, expectedMove: null, referencePrice: string, validFor: string}
     */
    private const array PARTLY_FILLED_TRADE_SIGNAL = ['symbol' => 'DEMO_B', 'confidence' => '0.66', 'horizon' => ['sessions' => 10], 'expectedMove' => null, 'referencePrice' => '7.10', 'validFor' => '+1 day'];

    private const string PARTLY_FILLED_LIMIT_PRICE = '7.12';

    /**
     * The trade signal of the lapsed order in orders.html, at the proposed limit price of 10.30 EUR, for 19 units. Its
     * signal validity ends before the operator decides.
     *
     * @var array{symbol: string, confidence: string, horizon: array{sessions: int}, expectedMove: null, referencePrice: string, validFor: string}
     */
    private const array LAPSED_TRADE_SIGNAL = ['symbol' => 'DEMO_A', 'confidence' => '0.63', 'horizon' => ['sessions' => 5], 'expectedMove' => null, 'referencePrice' => '10.25', 'validFor' => '+1 minute'];

    /**
     * The trade signal of the expired order in orders.html, whose limit price the operator changes to 6.60 EUR, for
     * 30 units. Two steps of the simulated broker fill 16 units, and its signal validity ends with the rest open.
     *
     * @var array{symbol: string, confidence: string, horizon: array{sessions: int}, expectedMove: null, referencePrice: string, validFor: string}
     */
    private const array EXPIRED_TRADE_SIGNAL = ['symbol' => 'DEMO_B', 'confidence' => '0.62', 'horizon' => ['sessions' => 10], 'expectedMove' => null, 'referencePrice' => '6.55', 'validFor' => '+1 minute'];

    private const string EXPIRED_LIMIT_PRICE = '6.60';

    /**
     * The trade signal of the open DEMO_C order in orders.html, whose limit price the operator changes to 27.40 EUR,
     * for 7 units. The simulated broker never fills an order for DEMO_C.
     *
     * @var array{symbol: string, confidence: string, horizon: array{dateIn: string}, expectedMove: null, referencePrice: string, validFor: string}
     */
    private const array UNFILLED_TRADE_SIGNAL = ['symbol' => 'DEMO_C', 'confidence' => '0.57', 'horizon' => ['dateIn' => '+3 weeks'], 'expectedMove' => null, 'referencePrice' => '27.30', 'validFor' => '+36 hours'];

    private const string UNFILLED_LIMIT_PRICE = '27.40';

    /**
     * The trade signal of the submitting DEMO_F order in orders.html, whose limit price the operator changes to 16.58
     * EUR, for 12 units. The simulated broker accepts every order for DEMO_F but loses the response to its submission,
     * and nothing queries its status, so it stays submitting.
     *
     * @var array{symbol: string, confidence: string, horizon: array{sessions: int}, expectedMove: null, referencePrice: string, validFor: string}
     */
    private const array SUBMITTING_TRADE_SIGNAL = ['symbol' => 'DEMO_F', 'confidence' => '0.60', 'horizon' => ['sessions' => 5], 'expectedMove' => null, 'referencePrice' => '16.50', 'validFor' => '+23 hours 30 minutes'];

    private const string SUBMITTING_LIMIT_PRICE = '16.58';

    /**
     * The trade signal of the cancelling DEMO_E order in orders.html, whose limit price the operator changes to 14.05
     * EUR, for 14 units. The simulated broker fills 5 units of every order for DEMO_E at its first step, and the
     * operator then cancels the order while it is open.
     *
     * @var array{symbol: string, confidence: string, horizon: array{sessions: int}, expectedMove: null, referencePrice: string, validFor: string}
     */
    private const array OPERATOR_CANCELLED_TRADE_SIGNAL = ['symbol' => 'DEMO_E', 'confidence' => '0.59', 'horizon' => ['sessions' => 5], 'expectedMove' => null, 'referencePrice' => '14.00', 'validFor' => '+1 day 30 minutes'];

    private const string OPERATOR_CANCELLED_LIMIT_PRICE = '14.05';

    /**
     * The trade signal of the cancelled DEMO_E order in orders.html, whose limit price the operator changes to 14.20
     * EUR, for 14 units. The simulated broker fills 5 units of every order for DEMO_E at its first step and cancels
     * the remainder on its own at its second.
     *
     * @var array{symbol: string, confidence: string, horizon: array{sessions: int}, expectedMove: null, referencePrice: string, validFor: string}
     */
    private const array BROKER_CANCELLED_TRADE_SIGNAL = ['symbol' => 'DEMO_E', 'confidence' => '0.56', 'horizon' => ['sessions' => 5], 'expectedMove' => null, 'referencePrice' => '14.15', 'validFor' => '+2 days'];

    private const string BROKER_CANCELLED_LIMIT_PRICE = '14.20';

    /** The time after seeding at which the seeder lets the signal validity of the lapsed and expired orders end. */
    private const string SIGNAL_VALIDITY_ENDS_AFTER = '+1 minute';

    public function __construct(
        private readonly CommandBusInterface $commandBus,
        private readonly TradeSignalIntakeOrchestrator $intakeOrchestrator,
        private readonly TradeSignalEvaluationOrchestrator $evaluationOrchestrator,
        private readonly SimulatedBrokerStep $simulatedBrokerStep,
    ) {}

    public function run(ClockInterface $clock, Container $container): void
    {
        $operatorId = OperatorModel::query()->where('email', BrowserTestOperatorSeeder::EMAIL)->value('id');
        if (! is_string($operatorId)) {
            throw new RuntimeException('The browser-test operator account decides on the seeded orders, so it is seeded first.');
        }

        $this->commandBus->dispatch(new CreateInvestmentConfigurationCommand(
            'seeder:'.self::class,
            self::INVESTMENT_CONFIGURATION,
            'EUR',
            'DEMO-ACC-001',
            '200.00',
            'EUR',
            '0.50',
            [self::ANALYTICS_APPLICATION],
        ));

        $seededAt = $clock->now()->setTimezone(new DateTimeZone('UTC'));
        foreach (self::TRADE_SIGNALS as $tradeSignal) {
            $this->orderOf($tradeSignal, $seededAt);
        }

        $this->commandBus->dispatch(new ApproveOrderCommand(
            $this->orderOf(self::APPROVED_TRADE_SIGNAL, $seededAt),
            $operatorId,
            self::APPROVED_LIMIT_PRICE,
        ));
        $refusedOrderId = $this->orderOf(self::REFUSED_TRADE_SIGNAL, $seededAt);
        $this->commandBus->dispatch(new RefuseOrderCommand($refusedOrderId, $operatorId));
        // No queue worker runs in the e2e environment, so the signal outcome is recorded here; the queued recording
        // would skip the trade signal, which then has its signal outcome.
        $this->commandBus->dispatch(new RecordSignalOutcomeCommand(new OrderId($refusedOrderId)));

        $this->seedOrdersWhoseSignalValidityEnds($operatorId, $seededAt, $container);

        $filledOrderId = $this->approvedOrderOf(self::FILLED_TRADE_SIGNAL, self::FILLED_LIMIT_PRICE, $operatorId, $seededAt);
        $rejectedOrderId = $this->approvedOrderOf(self::REJECTED_TRADE_SIGNAL, self::REJECTED_LIMIT_PRICE, $operatorId, $seededAt);
        $partlyFilledOrderId = $this->approvedOrderOf(self::PARTLY_FILLED_TRADE_SIGNAL, self::PARTLY_FILLED_LIMIT_PRICE, $operatorId, $seededAt);
        $submittingOrderId = $this->approvedOrderOf(self::SUBMITTING_TRADE_SIGNAL, self::SUBMITTING_LIMIT_PRICE, $operatorId, $seededAt);
        $operatorCancelledOrderId = $this->approvedOrderOf(self::OPERATOR_CANCELLED_TRADE_SIGNAL, self::OPERATOR_CANCELLED_LIMIT_PRICE, $operatorId, $seededAt);
        // Neither a queue worker nor the scheduler runs in the e2e environment, so the submissions, one run of the
        // simulated broker's step, and the recording of the signal outcomes run here.
        $this->submitDuringAnOpenTradingSession([$filledOrderId, $rejectedOrderId, $partlyFilledOrderId, $submittingOrderId, $operatorCancelledOrderId], $container);
        $this->simulatedBrokerStep->advance();
        $this->commandBus->dispatch(new RecordSignalOutcomeCommand($filledOrderId));
        $this->commandBus->dispatch(new RecordSignalOutcomeCommand($rejectedOrderId));
        // The cancellation request stays queued, and no later step of the simulated broker reaches the order, which
        // its second step would otherwise cancel on its own; so the order stays cancelling.
        $this->commandBus->dispatch(new CancelOrderCommand($operatorCancelledOrderId->toString(), $operatorId));
    }

    /**
     * Seeds the lapsed DEMO_A order, the expired DEMO_B order, the open DEMO_C order, and the DEMO_E order that the
     * simulated broker cancels on its own. Neither a queue worker nor the scheduler runs in the e2e environment, so the
     * seeder submits the DEMO_B, DEMO_C, and DEMO_E orders, runs two steps of the simulated broker, records the signal
     * outcome of the DEMO_E order, raises the time event "signal validity ends" once the signal validity of the DEMO_A
     * and DEMO_B orders has ended, runs the step that confirms the cancellation, and records the signal outcomes. The
     * end of signal validity is the only time that the seeder moves forward, through a clock of its own, which it then
     * removes.
     */
    private function seedOrdersWhoseSignalValidityEnds(string $operatorId, DateTimeImmutable $seededAt, Container $container): void
    {
        $lapsedOrderId = new OrderId($this->orderOf(self::LAPSED_TRADE_SIGNAL, $seededAt));
        $expiredOrderId = $this->approvedOrderOf(self::EXPIRED_TRADE_SIGNAL, self::EXPIRED_LIMIT_PRICE, $operatorId, $seededAt);
        $unfilledOrderId = $this->approvedOrderOf(self::UNFILLED_TRADE_SIGNAL, self::UNFILLED_LIMIT_PRICE, $operatorId, $seededAt);
        $brokerCancelledOrderId = $this->approvedOrderOf(self::BROKER_CANCELLED_TRADE_SIGNAL, self::BROKER_CANCELLED_LIMIT_PRICE, $operatorId, $seededAt);
        $this->submitDuringAnOpenTradingSession([$expiredOrderId, $unfilledOrderId, $brokerCancelledOrderId], $container);
        $this->simulatedBrokerStep->advance();
        $this->simulatedBrokerStep->advance();
        $this->commandBus->dispatch(new RecordSignalOutcomeCommand($brokerCancelledOrderId));

        $signalValidityEnded = $seededAt->modify(self::SIGNAL_VALIDITY_ENDS_AFTER);
        // A clock of its own that stands still at that time; the application's clock is not changed.
        $clock = new FactoryImmutable;
        $clock->setTestNow($signalValidityEnded);
        $container->instance(ClockInterface::class, $clock);
        $container->make(SignalValidityEndOrchestrator::class)->endSignalValidityOfOrders();
        $container->make(SimulatedBrokerStep::class)->advance();
        $this->commandBus->dispatch(new RecordSignalOutcomeCommand($lapsedOrderId));
        $this->commandBus->dispatch(new RecordSignalOutcomeCommand($expiredOrderId));
        // A failure fails the whole seeding, so the clock is removed only after a successful run.
        $container->forgetInstance(ClockInterface::class);
    }

    /**
     * Submits the orders through a trading session calendar of its own, in which every exchange is open, and leaves the
     * application's own calendar in place for everything else.
     *
     * @param  list<OrderId>  $orderIds
     */
    private function submitDuringAnOpenTradingSession(array $orderIds, Container $container): void
    {
        $container->instance(TradingSessionCalendarInterface::class, new readonly class implements TradingSessionCalendarInterface
        {
            public function isOpen(Mic $exchange, DateTimeImmutable $at): bool
            {
                return true;
            }

            public function nextOpening(Mic $exchange, DateTimeImmutable $after): ?DateTimeImmutable
            {
                return null;
            }
        });
        $submissionOrchestrator = $container->make(OrderSubmissionOrchestrator::class);
        foreach ($orderIds as $orderId) {
            $submissionOrchestrator->submit($orderId);
        }
        // A failed submission fails the whole seeding, so the calendar is restored only after a successful one.
        $container->forgetInstance(TradingSessionCalendarInterface::class);
    }

    /**
     * Receives and evaluates a trade signal, lets the operator approve its order at the new limit price, and returns
     * the ID of the order.
     *
     * @param  array{symbol: string, confidence: string, horizon: array{sessions: int}|array{dateIn: string}, expectedMove: null, referencePrice: string, validFor: string}  $tradeSignal
     */
    private function approvedOrderOf(array $tradeSignal, string $limitPrice, string $operatorId, DateTimeImmutable $seededAt): OrderId
    {
        $orderId = $this->orderOf($tradeSignal, $seededAt);
        $this->commandBus->dispatch(new ApproveOrderCommand($orderId, $operatorId, $limitPrice));

        return new OrderId($orderId);
    }

    /**
     * Receives and evaluates a trade signal, and returns the ID of the order that its evaluation creates.
     *
     * @param  array{symbol: string, confidence: string, horizon: array{sessions: int}|array{dateIn: string}, expectedMove: array{min: string, max: string}|null, referencePrice: string, validFor: string}  $tradeSignal
     */
    private function orderOf(array $tradeSignal, DateTimeImmutable $seededAt): string
    {
        $id = Str::uuid7()->toString();
        $body = $this->messageBody($id, $tradeSignal, $seededAt);
        $result = $this->intakeOrchestrator->receive($body, self::ANALYTICS_APPLICATION);
        if ($result !== TradeSignalIntakeResult::Accepted) {
            throw new RuntimeException(sprintf('The trade signal of %s was not accepted.', $tradeSignal['symbol']));
        }
        // No queue worker runs in the e2e environment, so the evaluation runs here.
        $this->evaluationOrchestrator->evaluate(new TradeSignalId($id));

        $orderId = OrderModel::query()->where('trade_signal_id', $id)->value('id');
        if (! is_string($orderId)) {
            throw new RuntimeException(sprintf('The trade signal of %s created no order.', $tradeSignal['symbol']));
        }

        return $orderId;
    }

    /**
     * @param  array{symbol: string, confidence: string, horizon: array{sessions: int}|array{dateIn: string}, expectedMove: array{min: string, max: string}|null, referencePrice: string, validFor: string}  $tradeSignal
     */
    private function messageBody(string $id, array $tradeSignal, DateTimeImmutable $seededAt): string
    {
        $time = $seededAt->format('Y-m-d\TH:i:s\Z');
        $message = [
            'id' => $id,
            'source' => self::ANALYTICS_APPLICATION,
            'type' => 'tm.trade-signal.v1',
            'time' => $time,
            'investmentConfigurationRef' => self::INVESTMENT_CONFIGURATION,
            'instrument' => ['symbol' => $tradeSignal['symbol'], 'mic' => 'DEMO'],
            'direction' => 'long',
            'confidence' => $tradeSignal['confidence'],
            'horizon' => isset($tradeSignal['horizon']['dateIn'])
                ? ['at' => $seededAt->modify($tradeSignal['horizon']['dateIn'])->format('Y-m-d')]
                : $tradeSignal['horizon'],
            'referencePrice' => ['amount' => $tradeSignal['referencePrice'], 'currency' => 'EUR', 'asOf' => $time],
            'validUntil' => $seededAt->modify($tradeSignal['validFor'])->format('Y-m-d\TH:i:s\Z'),
        ];
        if ($tradeSignal['expectedMove'] !== null) {
            $message['expectedMove'] = $tradeSignal['expectedMove'];
        }

        return json_encode($message, JSON_THROW_ON_ERROR);
    }
}
