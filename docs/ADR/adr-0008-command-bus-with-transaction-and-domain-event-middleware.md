# ADR-0008: Command bus with transaction and domain event middleware, and aggregates that record events through a recorder

Date: 2026-12-05

Status: Proposed

## Context

Each use case opens its transaction through `TransactionManagerInterface`, calls the aggregate, saves it, and dispatches the events the aggregate released with `releaseEvents()` through `DomainEventBusInterface` ([ADR-0007](adr-0007-domain-event-bus-with-its-own-laravel-dispatcher.md)). `Order`, `TradeSignal`, and `InvestmentConfiguration` keep the recorded events in a private buffer until then. All eight calls are correct, but every use case has to remember to collect the events, and a signature such as `approve(): void` does not show that the operation produced one.

TM-013C set out to remove the buffers by returning each event from its operation. Its implementation in PR #65 needed a type that carries a new aggregate together with its creation event, and a second type for the two outcomes of `TradeSignal::createOrder()`. The owner closed that PR without merging. TM-013C itself is still approved and changes in its own task-change PR once this ADR is accepted. In the owner's model a named constructor or an operation checks the invariants and changes the state, the fact leaves the aggregate at the moment it happens, and the use case does not collect it.

Laravel ships a command bus, `Illuminate\Bus\Dispatcher` (laravel/framework 13.45), with a map from commands to handlers and a pipeline of middleware ("pipes"). Queued jobs also run through the application's dispatcher, because `CallQueuedHandler` calls its `dispatchNow()`. Pipes set on that dispatcher would therefore wrap every queued job.

## Decision

Every state change goes through `CommandBusInterface`, a port in `Application/Port/`, and the bus has one mode: each command runs in one transaction. Its adapter dispatches through an `Illuminate\Bus\Dispatcher` instance of its own, which `TradingServiceProvider` creates as a singleton with one map of commands to handlers and one pipe, a middleware for transactions and domain events. The Ui layer, the queue jobs, and the orchestrators send the commands.

Every command implements `CommandInterface`, which provides the `AuditContext` for the events its handler records. A command whose aggregates record no events, such as the operator's account commands, still names its actor. For every command the middleware:

1. refuses the command if another command is still running, so that a command never runs as a savepoint inside another command. The middleware tracks its own commands instead of the connection's transaction level, so a command still runs inside a transaction that no command opened, such as the one `RefreshDatabase` opens around a feature test;
2. opens the transaction through `TransactionManagerInterface`;
3. runs the handler;
4. dispatches the events recorded during the handler through `DomainEventBusInterface` with the command's context;
5. commits, or on any failure rolls back, discards the recorded events, and ends the command, so that the next command in a long-running process starts clean.

Only the middleware depends on `TransactionManagerInterface`, apart from its adapter `LaravelTransactionManager` and the service provider that binds them. A PHPat rule enforces that. A PHPStan rule through `spaze/phpstan-disallowed-calls` lets only `LaravelTransactionManager` call `transaction()`, `beginTransaction()`, `commit()`, and `rollBack()` on a database connection, including through the `DB` facade, so that no class opens a transaction past the port. Tests are exempt.

Aggregate operations and named constructors take `DomainEventRecorderInterface`, a port in the Domain layer, as an argument and record each event when the change happens. A named constructor returns the aggregate, and an operation returns no event. The aggregates keep no event buffer, and `releaseEvents()` is removed. Rebuilding an aggregate from stored state records nothing.

The recorder's adapter keeps one frame of events per command. The frame is also the middleware's record of the running command. A command never dispatches another command's events, and an event recorded outside a command is refused. Handlers receive the recorder by injection and pass it to the aggregate.

An orchestrator is an application service, not a command. A job or the RabbitMQ consumer calls it directly, and it sends one command per step through the bus, keeping remote calls, such as the broker's instrument lookup, between the steps. Trade signal evaluation is such an orchestrator, and so is trade signal intake, which sends either the command that sets a message aside or the command that registers the trade signal. Signal outcome recording runs in one transaction, so it becomes a single command.

Signal outcome recording checks that the end of an order released only `TradeSignalDeclined`, and the evaluation's `complete()` step checks that a step released only `TradeSignalDeclined` or `TradeSignalRejected`. Both checks guard against events left in a buffer from an earlier operation, and both go. Without a buffer a command records only the events of its own operations, and the domain unit tests of `endAfterOrder()`, `evaluateValidityAndDirection()`, `checkInstrument()`, and `createOrder()` cover the events those operations record.

ADR-0007's decision stands: the domain event bus keeps its own Laravel dispatcher and its `AuditContext`. Only the place that opens the transaction and dispatches the events moves from each use case to the middleware.

## Spike

A throwaway spike outside the repository ran the design on `Illuminate\Bus\Dispatcher` 13.45 with an in-memory SQLite connection. It confirmed that:

- the handler's result passes back through the pipeline;
- an aggregate change and its audit record commit together, and an operation that records no event writes no audit record;
- a failing domain event handler rolls back the aggregate change and its audit records, and the next command dispatches only its own events;
- an orchestrator's steps commit separately, each with its own context, and a failure in the second step leaves the first committed;
- a command sent from a running command is refused, while a command sent inside an outer transaction that no command opened runs as a savepoint and disappears with the outer rollback;
- an event recorded outside a command is refused;
- a domain unit test needs only a plain recorder, with no container or database.

## Alternatives considered

- Keep the buffer and `releaseEvents()`. It works today, but each use case must remember to collect the events, and the fact does not leave the aggregate when it happens.
- Return the events from the operations (TM-013C as implemented). Creation then needs a type that carries the aggregate together with its event, and `createOrder()` needs a type for its two outcomes.
- A decider: the named constructor returns the creation event, and the aggregate is built from it. The event exists before the aggregate, and a third way of building an aggregate needs its own PHPStan rule.
- A recorder held by the aggregate as a field, injected by a factory and again after loading. Repositories rebuild aggregates through `fromStoredState()` and would have to inject it, and the aggregate would keep a dependency for its whole life.
- A static recorder that aggregates call directly. It is global state that long-running processes, the queue worker and the RabbitMQ consumer, must clear between commands, and tests share it.
- The recorder as an argument, with each use case still dispatching the events. Nothing then stops a use case from forgetting to dispatch.
- Pipes on the application's dispatcher. Every queued job would run through the transaction middleware.
- Symfony Messenger or another command bus package. It would add a dependency for what the installed dispatcher already does.

## Consequences and trade-offs

- No use case can forget to dispatch its events, and handlers lose their transaction code and dispatch calls.
- Every operation that records an event takes one more argument.
- The Ui layer, the jobs, and the orchestrators call the bus instead of the handlers. The command map in `TradingServiceProvider` is one more place to register a use case, beside `DOMAIN_EVENT_HANDLERS`.
- The transaction boundary moves from the handler to the middleware. A handler can no longer open a second transaction, so a process with several transactions becomes an orchestrator with step commands. Code that opens a transaction today outside a use case, such as `BrowserTestOperatorSeeder`, sends commands instead.
- A command must carry everything its `AuditContext` needs, such as the source and message metadata at trade signal intake or the operator's note at refusal.
- A handler still translates exceptions raised inside the transaction, such as a version conflict at `save()`, and rethrows them, so the middleware rolls back.
- The recorder holds state in long-running processes. Its frames keep commands apart, and a failed command closes its frame.
- The middleware no longer refuses a transaction opened outside the bus, so the PHPat and PHPStan rules on transactions are what keep an outer transaction from wrapping several commands.
- A future transaction retry belongs in the middleware and reruns the whole handler, so every attempt loads or creates a fresh aggregate and starts an empty frame.
- In feature tests that use `RefreshDatabase`, a command runs as a savepoint inside the test's transaction, as the use cases' transactions do today. Tests that need real commits, such as the atomicity and concurrency tests, keep using `DatabaseTruncation`.
- Queries do not go through the bus.
- architecture.md changes its domain events rule, its rule that application handlers define the transaction boundary, its retry rule, its rule that jobs invoke plain application handlers, and its target layout.
- architecture.md's dependency rules change together with `tests/Architecture/ArchitectureRules.php` and the PHPStan configuration: a new PHPat rule on `TransactionManagerInterface`, a new disallowed-calls rule on connection transactions, and the PHPat rule that lets `ReceiveTradeSignalCommandHandler` depend on `AuditTrailInterface` and `IntegrationEventPublisherInterface`, which moves to the handlers of the intake's commands.
- ADR-0007's References get a short note that use cases no longer open their own transactions or dispatch the events through the port; the middleware does both.
