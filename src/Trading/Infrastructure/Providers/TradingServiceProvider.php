<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Infrastructure\Providers;

use Carbon\FactoryImmutable;
use Illuminate\Auth\AuthManager;
use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Cache\RateLimiter;
use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Contracts\Hashing\Hasher;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Events\Dispatcher as EventDispatcher;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;
use Livewire\Livewire;
use PhpAmqpLib\Connection\AMQPConnectionConfig;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use TradeManeuver\Trading\Application\InvestmentConfiguration\Command\CreateInvestmentConfiguration\CreateInvestmentConfigurationCommand;
use TradeManeuver\Trading\Application\InvestmentConfiguration\Command\CreateInvestmentConfiguration\CreateInvestmentConfigurationCommandHandler;
use TradeManeuver\Trading\Application\InvestmentConfiguration\Command\EditInvestmentConfiguration\EditInvestmentConfigurationCommand;
use TradeManeuver\Trading\Application\InvestmentConfiguration\Command\EditInvestmentConfiguration\EditInvestmentConfigurationCommandHandler;
use TradeManeuver\Trading\Application\InvestmentConfiguration\DomainEventHandler\InvestmentConfigurationCreatedAuditHandler;
use TradeManeuver\Trading\Application\InvestmentConfiguration\DomainEventHandler\InvestmentConfigurationEditedAuditHandler;
use TradeManeuver\Trading\Application\Operator\Command\ConfirmOperatorTotpCode\ConfirmOperatorTotpCodeCommand;
use TradeManeuver\Trading\Application\Operator\Command\ConfirmOperatorTotpCode\ConfirmOperatorTotpCodeCommandHandler;
use TradeManeuver\Trading\Application\Operator\Command\CreateOperator\CreateOperatorCommand;
use TradeManeuver\Trading\Application\Operator\Command\CreateOperator\CreateOperatorCommandHandler;
use TradeManeuver\Trading\Application\Operator\Command\EnrolOperatorTotp\EnrolOperatorTotpCommand;
use TradeManeuver\Trading\Application\Operator\Command\EnrolOperatorTotp\EnrolOperatorTotpCommandHandler;
use TradeManeuver\Trading\Application\Operator\Command\ResetOperatorPassword\ResetOperatorPasswordCommand;
use TradeManeuver\Trading\Application\Operator\Command\ResetOperatorPassword\ResetOperatorPasswordCommandHandler;
use TradeManeuver\Trading\Application\Order\Command\ApproveOrder\ApproveOrderCommand;
use TradeManeuver\Trading\Application\Order\Command\ApproveOrder\ApproveOrderCommandHandler;
use TradeManeuver\Trading\Application\Order\Command\CancelOrder\CancelOrderCommand;
use TradeManeuver\Trading\Application\Order\Command\CancelOrder\CancelOrderCommandHandler;
use TradeManeuver\Trading\Application\Order\Command\EndOrderSignalValidity\EndOrderSignalValidityCommand;
use TradeManeuver\Trading\Application\Order\Command\EndOrderSignalValidity\EndOrderSignalValidityCommandHandler;
use TradeManeuver\Trading\Application\Order\Command\RecordOrderAcceptance\RecordOrderAcceptanceCommand;
use TradeManeuver\Trading\Application\Order\Command\RecordOrderAcceptance\RecordOrderAcceptanceCommandHandler;
use TradeManeuver\Trading\Application\Order\Command\RecordOrderCancellation\RecordOrderCancellationCommand;
use TradeManeuver\Trading\Application\Order\Command\RecordOrderCancellation\RecordOrderCancellationCommandHandler;
use TradeManeuver\Trading\Application\Order\Command\RecordOrderCancellationByBroker\RecordOrderCancellationByBrokerCommand;
use TradeManeuver\Trading\Application\Order\Command\RecordOrderCancellationByBroker\RecordOrderCancellationByBrokerCommandHandler;
use TradeManeuver\Trading\Application\Order\Command\RecordOrderFill\RecordOrderFillCommand;
use TradeManeuver\Trading\Application\Order\Command\RecordOrderFill\RecordOrderFillCommandHandler;
use TradeManeuver\Trading\Application\Order\Command\RecordOrderRejection\RecordOrderRejectionCommand;
use TradeManeuver\Trading\Application\Order\Command\RecordOrderRejection\RecordOrderRejectionCommandHandler;
use TradeManeuver\Trading\Application\Order\Command\RecordOrderStatusAtBroker\RecordOrderStatusAtBrokerCommand;
use TradeManeuver\Trading\Application\Order\Command\RecordOrderStatusAtBroker\RecordOrderStatusAtBrokerCommandHandler;
use TradeManeuver\Trading\Application\Order\Command\RefuseOrder\RefuseOrderCommand;
use TradeManeuver\Trading\Application\Order\Command\RefuseOrder\RefuseOrderCommandHandler;
use TradeManeuver\Trading\Application\Order\Command\StartOrderSubmission\StartOrderSubmissionCommand;
use TradeManeuver\Trading\Application\Order\Command\StartOrderSubmission\StartOrderSubmissionCommandHandler;
use TradeManeuver\Trading\Application\Order\DomainEventHandler\OrderAcceptedAuditHandler;
use TradeManeuver\Trading\Application\Order\DomainEventHandler\OrderApprovedAuditHandler;
use TradeManeuver\Trading\Application\Order\DomainEventHandler\OrderCancellationStartedAuditHandler;
use TradeManeuver\Trading\Application\Order\DomainEventHandler\OrderCancelledAuditHandler;
use TradeManeuver\Trading\Application\Order\DomainEventHandler\OrderCreatedAuditHandler;
use TradeManeuver\Trading\Application\Order\DomainEventHandler\OrderExpiredAuditHandler;
use TradeManeuver\Trading\Application\Order\DomainEventHandler\OrderFilledAuditHandler;
use TradeManeuver\Trading\Application\Order\DomainEventHandler\OrderLapsedAuditHandler;
use TradeManeuver\Trading\Application\Order\DomainEventHandler\OrderPartlyFilledAuditHandler;
use TradeManeuver\Trading\Application\Order\DomainEventHandler\OrderRefusedAuditHandler;
use TradeManeuver\Trading\Application\Order\DomainEventHandler\OrderRejectedAuditHandler;
use TradeManeuver\Trading\Application\Order\DomainEventHandler\OrderSubmissionStartedAuditHandler;
use TradeManeuver\Trading\Application\Order\Query\OrderQueryInterface;
use TradeManeuver\Trading\Application\Port\AnalyticsApplicationRegistryInterface;
use TradeManeuver\Trading\Application\Port\AuditTrailInterface;
use TradeManeuver\Trading\Application\Port\BrokerGatewayInterface;
use TradeManeuver\Trading\Application\Port\CommandBusInterface;
use TradeManeuver\Trading\Application\Port\CommandInterface;
use TradeManeuver\Trading\Application\Port\DomainEventBusInterface;
use TradeManeuver\Trading\Application\Port\InboxInterface;
use TradeManeuver\Trading\Application\Port\IntegrationEventPublisherInterface;
use TradeManeuver\Trading\Application\Port\OrderCancellationRequestQueueInterface;
use TradeManeuver\Trading\Application\Port\OrderSubmissionQueueInterface;
use TradeManeuver\Trading\Application\Port\PasswordHasherInterface;
use TradeManeuver\Trading\Application\Port\SignalOutcomeRecordingQueueInterface;
use TradeManeuver\Trading\Application\Port\TotpAuthenticatorInterface;
use TradeManeuver\Trading\Application\Port\TradeSignalEvaluationQueueInterface;
use TradeManeuver\Trading\Application\Port\TradingSessionCalendarInterface;
use TradeManeuver\Trading\Application\Port\TransactionManagerInterface;
use TradeManeuver\Trading\Application\TradeSignal\Command\CheckTradeSignalInstrument\CheckTradeSignalInstrumentCommand;
use TradeManeuver\Trading\Application\TradeSignal\Command\CheckTradeSignalInstrument\CheckTradeSignalInstrumentCommandHandler;
use TradeManeuver\Trading\Application\TradeSignal\Command\CreateOrderForTradeSignal\CreateOrderForTradeSignalCommand;
use TradeManeuver\Trading\Application\TradeSignal\Command\CreateOrderForTradeSignal\CreateOrderForTradeSignalCommandHandler;
use TradeManeuver\Trading\Application\TradeSignal\Command\EvaluateTradeSignalValidityAndDirection\EvaluateTradeSignalValidityAndDirectionCommand;
use TradeManeuver\Trading\Application\TradeSignal\Command\EvaluateTradeSignalValidityAndDirection\EvaluateTradeSignalValidityAndDirectionCommandHandler;
use TradeManeuver\Trading\Application\TradeSignal\Command\ReceiveTradeSignal\ReceiveTradeSignalCommand;
use TradeManeuver\Trading\Application\TradeSignal\Command\ReceiveTradeSignal\ReceiveTradeSignalCommandHandler;
use TradeManeuver\Trading\Application\TradeSignal\Command\RecordSignalOutcome\RecordSignalOutcomeCommand;
use TradeManeuver\Trading\Application\TradeSignal\Command\RecordSignalOutcome\RecordSignalOutcomeCommandHandler;
use TradeManeuver\Trading\Application\TradeSignal\Command\SetAsideTradeSignalMessage\SetAsideTradeSignalMessageCommand;
use TradeManeuver\Trading\Application\TradeSignal\Command\SetAsideTradeSignalMessage\SetAsideTradeSignalMessageCommandHandler;
use TradeManeuver\Trading\Application\TradeSignal\DomainEventHandler\TradeSignalDeclinedSignalOutcomeHandler;
use TradeManeuver\Trading\Application\TradeSignal\DomainEventHandler\TradeSignalOrderEndedSignalOutcomeHandler;
use TradeManeuver\Trading\Application\TradeSignal\DomainEventHandler\TradeSignalReceivedAuditHandler;
use TradeManeuver\Trading\Application\TradeSignal\DomainEventHandler\TradeSignalRejectedSignalOutcomeHandler;
use TradeManeuver\Trading\Application\Workflow\OrderSubmission\OrderSubmissionOrchestrator;
use TradeManeuver\Trading\Application\Workflow\SignalValidityEnd\SignalValidityEndOrchestrator;
use TradeManeuver\Trading\Application\Workflow\SubmissionResolution\SubmissionResolutionOrchestrator;
use TradeManeuver\Trading\Application\Workflow\SubmissionResolution\SubmissionResolutionSchedule;
use TradeManeuver\Trading\Application\Workflow\SubmissionResolution\SubmissionResolutionStoreInterface;
use TradeManeuver\Trading\Application\Workflow\TradeSignalEvaluation\TradeSignalEvaluationStoreInterface;
use TradeManeuver\Trading\Domain\DomainEventRecorderInterface;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\Event\InvestmentConfigurationCreated;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\Event\InvestmentConfigurationEdited;
use TradeManeuver\Trading\Domain\InvestmentConfiguration\Repository\InvestmentConfigurationRepositoryInterface;
use TradeManeuver\Trading\Domain\Operator\Repository\OperatorRepositoryInterface;
use TradeManeuver\Trading\Domain\Order\Event\OrderAccepted;
use TradeManeuver\Trading\Domain\Order\Event\OrderApproved;
use TradeManeuver\Trading\Domain\Order\Event\OrderCancellationStarted;
use TradeManeuver\Trading\Domain\Order\Event\OrderCancelled;
use TradeManeuver\Trading\Domain\Order\Event\OrderCreated;
use TradeManeuver\Trading\Domain\Order\Event\OrderExpired;
use TradeManeuver\Trading\Domain\Order\Event\OrderFilled;
use TradeManeuver\Trading\Domain\Order\Event\OrderLapsed;
use TradeManeuver\Trading\Domain\Order\Event\OrderPartlyFilled;
use TradeManeuver\Trading\Domain\Order\Event\OrderRefused;
use TradeManeuver\Trading\Domain\Order\Event\OrderRejected;
use TradeManeuver\Trading\Domain\Order\Event\OrderSubmissionStarted;
use TradeManeuver\Trading\Domain\Order\Repository\OrderRepositoryInterface;
use TradeManeuver\Trading\Domain\TradeSignal\Event\TradeSignalDeclined;
use TradeManeuver\Trading\Domain\TradeSignal\Event\TradeSignalOrderEnded;
use TradeManeuver\Trading\Domain\TradeSignal\Event\TradeSignalReceived;
use TradeManeuver\Trading\Domain\TradeSignal\Event\TradeSignalRejected;
use TradeManeuver\Trading\Domain\TradeSignal\Repository\TradeSignalRepositoryInterface;
use TradeManeuver\Trading\Infrastructure\AnalyticsApplication\ConfiguredAnalyticsApplicationRegistry;
use TradeManeuver\Trading\Infrastructure\Audit\PostgresAuditTrail;
use TradeManeuver\Trading\Infrastructure\Broker\SimulatedBroker;
use TradeManeuver\Trading\Infrastructure\Broker\SimulatedBrokerStep;
use TradeManeuver\Trading\Infrastructure\InvestmentConfiguration\InvestmentConfigurationRepository;
use TradeManeuver\Trading\Infrastructure\Messaging\CommandTransactionMiddleware;
use TradeManeuver\Trading\Infrastructure\Messaging\Inbox\PostgresInbox;
use TradeManeuver\Trading\Infrastructure\Messaging\InMemoryDomainEventRecorder;
use TradeManeuver\Trading\Infrastructure\Messaging\Jobs\QueuedOrderCancellationRequest;
use TradeManeuver\Trading\Infrastructure\Messaging\Jobs\QueuedOrderSubmission;
use TradeManeuver\Trading\Infrastructure\Messaging\Jobs\QueuedSignalOutcomeRecording;
use TradeManeuver\Trading\Infrastructure\Messaging\Jobs\QueuedTradeSignalEvaluation;
use TradeManeuver\Trading\Infrastructure\Messaging\LaravelCommandBus;
use TradeManeuver\Trading\Infrastructure\Messaging\LaravelDomainEventBus;
use TradeManeuver\Trading\Infrastructure\Messaging\Outbox\OutboxIntegrationEventPublisher;
use TradeManeuver\Trading\Infrastructure\Messaging\Outbox\SignalOutcomePublisherInterface;
use TradeManeuver\Trading\Infrastructure\Messaging\RabbitMq\RabbitMqSignalOutcomePublisher;
use TradeManeuver\Trading\Infrastructure\Operator\Eloquent\OperatorModel;
use TradeManeuver\Trading\Infrastructure\Operator\Google2FaTotpAuthenticator;
use TradeManeuver\Trading\Infrastructure\Operator\LaravelPasswordHasher;
use TradeManeuver\Trading\Infrastructure\Operator\OperatorRepository;
use TradeManeuver\Trading\Infrastructure\Order\OrderQuery;
use TradeManeuver\Trading\Infrastructure\Order\OrderRepository;
use TradeManeuver\Trading\Infrastructure\Persistence\LaravelTransactionManager;
use TradeManeuver\Trading\Infrastructure\TradeSignal\TradeSignalRepository;
use TradeManeuver\Trading\Infrastructure\TradingSession\StaticTradingSessionCalendar;
use TradeManeuver\Trading\Infrastructure\Workflow\SubmissionResolutionStore;
use TradeManeuver\Trading\Infrastructure\Workflow\TradeSignalEvaluationStore;
use TradeManeuver\Trading\Ui\ConsoleCommands\CreateInvestmentConfigurationCommand as CreateInvestmentConfigurationConsoleCommand;
use TradeManeuver\Trading\Ui\ConsoleCommands\CreateOperatorCommand as CreateOperatorConsoleCommand;
use TradeManeuver\Trading\Ui\ConsoleCommands\EnrolOperatorTotpCommand as EnrolOperatorTotpConsoleCommand;
use TradeManeuver\Trading\Ui\ConsoleCommands\ResetOperatorPasswordCommand as ResetOperatorPasswordConsoleCommand;
use TradeManeuver\Trading\Ui\Http\Web\OperatorLoginThrottle;
use TradeManeuver\Trading\Ui\Livewire\EditInvestmentConfiguration;
use TradeManeuver\Trading\Ui\Livewire\Orders;
use TradeManeuver\Trading\Ui\Livewire\OrdersAwaitingApprovalCount;
use TradeManeuver\Trading\Ui\Livewire\Start;
use TradeManeuver\Trading\Ui\Messaging\ConsumeTradeSignalsCommand;

final class TradingServiceProvider extends ServiceProvider
{
    /**
     * Each Trading command's handler, which the command bus calls inside the command's transaction.
     *
     * @var array<class-string<CommandInterface<mixed>>, class-string>
     */
    private const array COMMAND_HANDLERS = [
        CreateInvestmentConfigurationCommand::class => CreateInvestmentConfigurationCommandHandler::class,
        EditInvestmentConfigurationCommand::class => EditInvestmentConfigurationCommandHandler::class,
        ApproveOrderCommand::class => ApproveOrderCommandHandler::class,
        RefuseOrderCommand::class => RefuseOrderCommandHandler::class,
        CancelOrderCommand::class => CancelOrderCommandHandler::class,
        StartOrderSubmissionCommand::class => StartOrderSubmissionCommandHandler::class,
        RecordOrderAcceptanceCommand::class => RecordOrderAcceptanceCommandHandler::class,
        RecordOrderRejectionCommand::class => RecordOrderRejectionCommandHandler::class,
        RecordOrderFillCommand::class => RecordOrderFillCommandHandler::class,
        EndOrderSignalValidityCommand::class => EndOrderSignalValidityCommandHandler::class,
        RecordOrderCancellationCommand::class => RecordOrderCancellationCommandHandler::class,
        RecordOrderCancellationByBrokerCommand::class => RecordOrderCancellationByBrokerCommandHandler::class,
        RecordOrderStatusAtBrokerCommand::class => RecordOrderStatusAtBrokerCommandHandler::class,
        SetAsideTradeSignalMessageCommand::class => SetAsideTradeSignalMessageCommandHandler::class,
        ReceiveTradeSignalCommand::class => ReceiveTradeSignalCommandHandler::class,
        EvaluateTradeSignalValidityAndDirectionCommand::class => EvaluateTradeSignalValidityAndDirectionCommandHandler::class,
        CheckTradeSignalInstrumentCommand::class => CheckTradeSignalInstrumentCommandHandler::class,
        CreateOrderForTradeSignalCommand::class => CreateOrderForTradeSignalCommandHandler::class,
        RecordSignalOutcomeCommand::class => RecordSignalOutcomeCommandHandler::class,
        CreateOperatorCommand::class => CreateOperatorCommandHandler::class,
        EnrolOperatorTotpCommand::class => EnrolOperatorTotpCommandHandler::class,
        ResetOperatorPasswordCommand::class => ResetOperatorPasswordCommandHandler::class,
        ConfirmOperatorTotpCodeCommand::class => ConfirmOperatorTotpCodeCommandHandler::class,
    ];

    /**
     * The local reactions to domain events: each event's handlers, in the order the bus calls them.
     *
     * @var array<class-string, list<class-string>>
     */
    private const array DOMAIN_EVENT_HANDLERS = [
        TradeSignalReceived::class => [TradeSignalReceivedAuditHandler::class],
        TradeSignalRejected::class => [TradeSignalRejectedSignalOutcomeHandler::class],
        TradeSignalDeclined::class => [TradeSignalDeclinedSignalOutcomeHandler::class],
        TradeSignalOrderEnded::class => [TradeSignalOrderEndedSignalOutcomeHandler::class],
        OrderCreated::class => [OrderCreatedAuditHandler::class],
        OrderApproved::class => [OrderApprovedAuditHandler::class],
        OrderRefused::class => [OrderRefusedAuditHandler::class],
        OrderSubmissionStarted::class => [OrderSubmissionStartedAuditHandler::class],
        OrderAccepted::class => [OrderAcceptedAuditHandler::class],
        OrderRejected::class => [OrderRejectedAuditHandler::class],
        OrderPartlyFilled::class => [OrderPartlyFilledAuditHandler::class],
        OrderFilled::class => [OrderFilledAuditHandler::class],
        OrderLapsed::class => [OrderLapsedAuditHandler::class],
        OrderCancellationStarted::class => [OrderCancellationStartedAuditHandler::class],
        OrderExpired::class => [OrderExpiredAuditHandler::class],
        OrderCancelled::class => [OrderCancelledAuditHandler::class],
        InvestmentConfigurationCreated::class => [InvestmentConfigurationCreatedAuditHandler::class],
        InvestmentConfigurationEdited::class => [InvestmentConfigurationEditedAuditHandler::class],
    ];

    public function register(): void
    {
        $this->mergeConfigFrom(dirname(__DIR__).'/Resources/config.php', 'trading');

        $this->app->bind(InvestmentConfigurationRepositoryInterface::class, InvestmentConfigurationRepository::class);
        $this->app->bind(TradeSignalRepositoryInterface::class, TradeSignalRepository::class);
        $this->app->bind(OrderRepositoryInterface::class, OrderRepository::class);
        $this->app->bind(OrderQueryInterface::class, OrderQuery::class);
        $this->app->bind(OperatorRepositoryInterface::class, OperatorRepository::class);
        $this->app->bind(PasswordHasherInterface::class, LaravelPasswordHasher::class);
        $this->app->bind(TotpAuthenticatorInterface::class, Google2FaTotpAuthenticator::class);
        $this->app->bind(OperatorLoginThrottle::class, fn ($app): OperatorLoginThrottle => new OperatorLoginThrottle(
            $app->make(RateLimiter::class),
            (int) $app->make('config')->get('trading.operator_login.max_failed_attempts_per_minute'),
        ));
        $this->app->bind(ClockInterface::class, fn (): FactoryImmutable => FactoryImmutable::getDefaultInstance());
        $this->app->bind(
            AnalyticsApplicationRegistryInterface::class,
            fn ($app): ConfiguredAnalyticsApplicationRegistry => new ConfiguredAnalyticsApplicationRegistry(
                (array) $app->make('config')->get('trading.analytics_applications', []),
            ),
        );
        $this->app->bind(
            TransactionManagerInterface::class,
            fn ($app): LaravelTransactionManager => new LaravelTransactionManager($app->make(ConnectionInterface::class)),
        );
        $this->app->bind(
            AuditTrailInterface::class,
            fn ($app): PostgresAuditTrail => new PostgresAuditTrail($app->make(ConnectionInterface::class)),
        );
        $this->app->bind(
            InboxInterface::class,
            fn ($app): PostgresInbox => new PostgresInbox($app->make(ConnectionInterface::class)),
        );
        $this->app->bind(
            IntegrationEventPublisherInterface::class,
            fn ($app): OutboxIntegrationEventPublisher => new OutboxIntegrationEventPublisher(
                $app->make(ConnectionInterface::class),
                $app->make(ClockInterface::class),
                $app->make(Dispatcher::class),
            ),
        );
        $this->app->singleton(
            LaravelDomainEventBus::class,
            fn ($app): LaravelDomainEventBus => new LaravelDomainEventBus(new EventDispatcher($app)),
        );
        $this->app->alias(LaravelDomainEventBus::class, DomainEventBusInterface::class);
        // One recorder for the process, so the handlers record into the frames that the middleware opens.
        $this->app->singleton(InMemoryDomainEventRecorder::class);
        $this->app->alias(InMemoryDomainEventRecorder::class, DomainEventRecorderInterface::class);
        $this->app->singleton(
            CommandBusInterface::class,
            fn ($app): LaravelCommandBus => new LaravelCommandBus(
                $app,
                self::COMMAND_HANDLERS,
                new CommandTransactionMiddleware(
                    $app->make(TransactionManagerInterface::class),
                    $app->make(InMemoryDomainEventRecorder::class),
                    $app->make(DomainEventBusInterface::class),
                ),
            ),
        );
        $this->registerQueuedSteps();
        $this->app->bind(
            TradeSignalEvaluationStoreInterface::class,
            fn ($app): TradeSignalEvaluationStore => new TradeSignalEvaluationStore($app->make(ConnectionInterface::class)),
        );
        $this->registerSubmissionResolution();
        // The simulated broker is the only broker outside tests, so nothing chooses between adapters.
        $this->registerSimulatedBrokerConnection();
        $this->app->bind(
            BrokerGatewayInterface::class,
            fn ($app): SimulatedBroker => new SimulatedBroker(
                (array) $app->make('config')->get('trading.simulated_broker.instruments', []),
                $app->make('db')->connection(SimulatedBroker::CONNECTION),
                $app->make(ClockInterface::class),
            ),
        );
        $this->app->bind(SimulatedBrokerStep::class, fn ($app): SimulatedBrokerStep => new SimulatedBrokerStep(
            $app->make('db')->connection(SimulatedBroker::CONNECTION),
            $app->make(CommandBusInterface::class),
            $app->make(ClockInterface::class),
            $app->make(LoggerInterface::class),
        ));
        $this->app->bind(TradingSessionCalendarInterface::class, $this->selectedTradingSessionCalendar(...));
        $this->app->bind(AMQPConnectionConfig::class, function ($app): AMQPConnectionConfig {
            $config = $app->make('config');
            $connection = new AMQPConnectionConfig;
            $connection->setHost((string) $config->get('trading.rabbitmq.host'));
            $connection->setPort((int) $config->get('trading.rabbitmq.port'));
            $connection->setVhost((string) $config->get('trading.rabbitmq.vhost'));
            $connection->setUser((string) $config->get('trading.rabbitmq.user'));
            $connection->setPassword((string) $config->get('trading.rabbitmq.password'));

            return $connection;
        });
        $this->app->singleton(SignalOutcomePublisherInterface::class, RabbitMqSignalOutcomePublisher::class);
    }

    public function boot(): void
    {
        $this->callAfterResolving(Schedule::class, $this->scheduleSimulatedBrokerStep(...));
        // Registered first, so that an order whose signal validity ended lapses before a run of the same minute could
        // submit it.
        $this->callAfterResolving(Schedule::class, $this->scheduleSignalValidityEnd(...));
        $this->callAfterResolving(Schedule::class, $this->scheduleTradingSessionOpening(...));
        $this->callAfterResolving(Schedule::class, $this->scheduleUncertainSubmissionResolution(...));
        $this->loadMigrationsFrom(dirname(__DIR__).'/Resources/Migrations');
        $this->loadRoutesFrom(dirname(__DIR__, 2).'/Ui/Http/routes.php');
        Blade::anonymousComponentPath(resource_path('views/trading/components'), 'trading');
        Livewire::component('trading.start', Start::class);
        Livewire::component('trading.orders', Orders::class);
        Livewire::component('trading.orders-awaiting-approval-count', OrdersAwaitingApprovalCount::class);
        Livewire::component('trading.edit-investment-configuration', EditInvestmentConfiguration::class);
        $domainEventBus = $this->app->make(LaravelDomainEventBus::class);
        foreach (self::DOMAIN_EVENT_HANDLERS as $event => $handlers) {
            foreach ($handlers as $handler) {
                $domainEventBus->listen($event, $handler);
            }
        }
        $this->app->make(AuthManager::class)->provider(
            'trading-operators',
            fn ($app): EloquentUserProvider => new EloquentUserProvider($app->make(Hasher::class), OperatorModel::class),
        );

        if ($this->app->runningInConsole()) {
            $this->commands([
                CreateInvestmentConfigurationConsoleCommand::class,
                ConsumeTradeSignalsCommand::class,
                CreateOperatorConsoleCommand::class,
                ResetOperatorPasswordConsoleCommand::class,
                EnrolOperatorTotpConsoleCommand::class,
            ]);
        }
    }

    /**
     * The trading session calendar adapter that the configuration selects. Nothing else is chosen in its place, so a
     * missing or unknown selection fails instead of using a calendar the deployment did not ask for.
     */
    private function selectedTradingSessionCalendar(): TradingSessionCalendarInterface
    {
        $config = $this->app->make('config');
        $selection = $config->get('trading.trading_session_calendar.adapter');

        return match ($selection) {
            'static' => new StaticTradingSessionCalendar((array) $config->get('trading.trading_session_calendar.exchanges', [])),
            default => throw new InvalidArgumentException(sprintf(
                'TRADING_SESSION_CALENDAR must select the trading session calendar adapter "static", and it %s.',
                $selection === null || $selection === '' ? 'is not set' : sprintf('is "%s"', is_string($selection) ? $selection : get_debug_type($selection)),
            )),
        };
    }

    /**
     * The simulated broker writes on a connection of its own, a copy of the default one, so that its writes commit
     * independently of Trading's transactions, as a remote system's would.
     */
    private function registerSimulatedBrokerConnection(): void
    {
        $config = $this->app->make('config');
        $config->set(
            'database.connections.'.SimulatedBroker::CONNECTION,
            $config->get('database.connections.'.$config->get('database.default')),
        );
    }

    /**
     * The scheduler raises the time event "a trading session opens" every minute. A run still going when the next one
     * is due makes the next one skip.
     */
    private function scheduleTradingSessionOpening(Schedule $schedule): void
    {
        $schedule->call(fn () => $this->app->make(OrderSubmissionOrchestrator::class)->submitWaitingOrders())
            ->name('trading:trading-session-opens')
            ->everyMinute()
            ->withoutOverlapping();
    }

    /**
     * The scheduler raises the time event "signal validity ends" every minute. A run still going when the next one is
     * due makes the next one skip.
     */
    private function scheduleSignalValidityEnd(Schedule $schedule): void
    {
        $schedule->call(fn () => $this->app->make(SignalValidityEndOrchestrator::class)->endSignalValidityOfOrders())
            ->name('trading:signal-validity-ends')
            ->everyMinute()
            ->withoutOverlapping();
    }

    /**
     * The steps that a use case queues on Laravel's PostgreSQL queue in its own transaction.
     */
    private function registerQueuedSteps(): void
    {
        $this->app->bind(TradeSignalEvaluationQueueInterface::class, QueuedTradeSignalEvaluation::class);
        $this->app->bind(SignalOutcomeRecordingQueueInterface::class, QueuedSignalOutcomeRecording::class);
        $this->app->bind(OrderSubmissionQueueInterface::class, QueuedOrderSubmission::class);
        $this->app->bind(OrderCancellationRequestQueueInterface::class, QueuedOrderCancellationRequest::class);
    }

    /**
     * The backoff store and the schedule of the step that resolves uncertain submissions.
     */
    private function registerSubmissionResolution(): void
    {
        $this->app->bind(
            SubmissionResolutionStoreInterface::class,
            fn ($app): SubmissionResolutionStore => new SubmissionResolutionStore($app->make(ConnectionInterface::class)),
        );
        $this->app->bind(SubmissionResolutionSchedule::class, function ($app): SubmissionResolutionSchedule {
            $config = $app->make('config');

            // The configuration file reads the durations as integers.
            return new SubmissionResolutionSchedule(
                $config->get('trading.submission_resolution.grace_period_seconds'),
                $config->get('trading.submission_resolution.interval_seconds'),
                $config->get('trading.submission_resolution.max_backoff_seconds'),
            );
        });
    }

    /**
     * The scheduler runs the step that resolves uncertain submissions at the configured interval. A run still going
     * when the next one is due makes the next one skip.
     */
    private function scheduleUncertainSubmissionResolution(Schedule $schedule): void
    {
        $resolution = $schedule->call(fn () => $this->app->make(SubmissionResolutionOrchestrator::class)->resolveUncertainSubmissions())
            ->name('trading:uncertain-submission-resolution')
            ->withoutOverlapping();
        $this->runEveryConfiguredInterval($resolution, 'trading.submission_resolution.interval_seconds');
    }

    /**
     * The scheduler runs the simulated broker's step at the configured interval. A step still running when the next
     * one is due makes the next one skip.
     */
    private function scheduleSimulatedBrokerStep(Schedule $schedule): void
    {
        $step = $schedule->call(fn () => $this->app->make(SimulatedBrokerStep::class)->advance())
            ->name('trading:simulated-broker-step')
            ->withoutOverlapping();
        $this->runEveryConfiguredInterval($step, 'trading.simulated_broker.step_interval_seconds');
    }

    /**
     * Runs the scheduled event at the interval in seconds that the configuration key holds, one the scheduler offers.
     */
    private function runEveryConfiguredInterval(CallbackEvent $event, string $key): void
    {
        // The configuration file reads the interval as an integer.
        $seconds = $this->app->make('config')->get($key);
        match ($seconds) {
            1 => $event->everySecond(),
            2 => $event->everyTwoSeconds(),
            5 => $event->everyFiveSeconds(),
            10 => $event->everyTenSeconds(),
            15 => $event->everyFifteenSeconds(),
            20 => $event->everyTwentySeconds(),
            30 => $event->everyThirtySeconds(),
            60 => $event->everyMinute(),
            default => throw new InvalidArgumentException(sprintf(
                '%s must be one of 1, 2, 5, 10, 15, 20, 30, or 60, and it is %d.',
                $key,
                $seconds,
            )),
        };
    }
}
