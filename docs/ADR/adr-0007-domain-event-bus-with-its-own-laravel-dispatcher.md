# ADR-0007: Domain event bus on a Laravel dispatcher of its own, with an audit context per dispatch

Date: 2026-11-28

Status: Accepted

## Context

[The architecture](../architecture.md#domain-events) dispatches domain events to their local reactions synchronously, in the command's transaction, through `DomainEventBusInterface` and an infrastructure adapter. TM-012A implements the bus and moves the audit records, signal outcome messages, and log entries of every recorded domain event into handlers. Two questions came up that the architecture does not answer.

The first is which Laravel dispatcher the adapter uses. The application's global dispatcher also delivers framework events, accepts wildcard listeners, and is replaced by `Event::fake()` in tests.

The second is where a handler gets data that the use case holds but the event does not: the audit actor, the message metadata at intake, and the operator's note at refusal. TM-012A decides that events keep only domain facts, so the operator's note does not become part of `OrderRefused`.

TM-012A answers the second question. The implementation of TM-012A in PR #57 answers the first.

## Decision

`LaravelDomainEventBus` dispatches through an `Illuminate\Events\Dispatcher` instance of its own, which `TradingServiceProvider` creates as a singleton. The provider registers every handler in `boot()` from one map, `DOMAIN_EVENT_HANDLERS`, in the order the bus calls them. The adapter dispatches each event by its class name with the event and the context as the payload, because Laravel passes an event object to its listeners alone.

Each dispatch carries an `AuditContext` from `Application/Audit/`, with the audit actor and the extra audit values of the use case. Named constructors set the actor format: `analytics-application:<id>`, `operator:<id>`, and `trade-maneuver`. The public constructor takes an actor as given, such as the actor that the command to create an investment configuration carries. The context holds nothing else.

## References

The design follows the domain events of Vaughn Vernon's *Implementing Domain-Driven Design* (chapter 8), the project's primary DDD reference. An aggregate's change produces events, subscribers react to them synchronously in the transaction that changes the aggregate, and what other systems need is stored in that transaction and forwarded later. It differs from Vernon in two ways. Vernon's aggregates call the publisher themselves. Here an aggregate only records its events, and the use case dispatches them through a port, so the domain depends on no publisher. Vernon stores every event for forwarding. Here only the integration events go to the outbox. Both differences come from the [rules for domain and integration events](../architecture.md#domain-events-and-integration-events), not from this ADR.

Symfony Messenger is the comparison for readers who know Symfony. The bus matches a separate synchronous event bus that the command handler calls inside its Doctrine transaction. The dispatcher of its own matches a dedicated `event.bus`, the handler map matches the `#[AsMessageHandler]` registrations, and `AuditContext` matches a stamp, such as `HandlerArgumentsStamp`, that passes an extra argument to the handler. Events sent with `DispatchAfterCurrentBusStamp` would not match. Messenger registers `dispatch_after_current_bus` before `doctrine_transaction`, so those events wait until the command's handling, its transaction included, has finished, and the architecture forbids that for local reactions. The project does not use Messenger, because it is not installed, TM-005 set it aside for integration messaging, and a synchronous bus in one process needs neither its transports nor its retries. Nothing here matches Messenger's middleware chain, so each use case opens its own transaction.

Note: use cases no longer open their own transactions or dispatch the events through the port; the command bus's middleware does both ([ADR-0008](adr-0008-command-bus-with-transaction-and-domain-event-middleware.md)).

## Alternatives considered

- The global dispatcher with `Event::listen()`. It is Laravel's usual listener registration, but framework and wildcard listeners would receive domain events, and a test that fakes the framework's events would silently drop the audit records and signal outcome messages.
- Queued listeners. They would run outside the command's transaction, so an audit record or outbox entry could be lost or arrive without its aggregate change. The architecture forbids them for local reactions.
- Calling the handlers directly from the use cases. Every new path that ends a trade signal or changes an order would have to remember each reaction, which is what TM-012A removes.
- Adding the actor and the extra values to the domain events. The events would carry transport metadata and command data that are not domain facts.

## Consequences and trade-offs

- `DOMAIN_EVENT_HANDLERS` in `TradingServiceProvider` is the only place that registers reactions to domain events. A listener on the global dispatcher never receives one.
- Tests that fake Laravel's events still run the domain event handlers.
- Laravel's event tooling does not see domain events: `Event::assertDispatched()` cannot assert them, and `php artisan event:list` does not list their handlers. Tests check the handlers' effects instead, such as audit records, outbox entries, and log entries.
- A use case no longer shows its reactions to the events it dispatches. The handler map and the location `Application/{Aggregate}/DomainEventHandler/` make them findable.
- A handler that needs a value its event lacks gets it through `AuditContext` only if it is an audit value. Correlation and causation identifiers need their own decision and do not go into this context.
