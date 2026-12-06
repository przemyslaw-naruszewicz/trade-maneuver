# Architecture

These rules describe the target architecture. The code and the done tasks show what is implemented, and items marked Planned name tools that are not in place yet. Accepted ADRs record decisions about the target architecture, whether or not those decisions are implemented yet.

## Service purpose

Trade Maneuver is a portfolio and educational project. It uses only a simulated, fictional broker, fictional instruments and invented prices, with no real orders or services for other people. Integration with a real broker is out of scope. The local flow uses the demo analytics application, a fictional test producer. Any application that implements the contract can act as an [analytics application](dictionary.md).

Trade Maneuver will receive trade signals from analytics applications, evaluate them against its domain rules, decide on orders, coordinate their execution at a broker, and expose order status and signal outcomes. The analytics applications own analytical decision-making.

## Consistency and simplicity

- Solve each problem one way across the codebase. Reuse the mechanism already in place; add a second approach only for a requirement the first cannot meet, and record the reason, in an ADR when the decision is architecturally significant.
- Add no complexity, configuration, or extension point that a current requirement does not need.

## Object-oriented programming

- Use object-oriented programming throughout the application. Give each object clear responsibilities and encapsulate its behavior and state. Allow state changes only through domain behavior that protects invariants.
- Prefer composition, delegation, and explicit dependencies. Use inheritance only for substitutable types or framework contracts, such as Eloquent models, and never just to reuse code.
- Follow SOLID: the Single Responsibility, Open/Closed, Liskov Substitution, Interface Segregation, and Dependency Inversion principles.
- Use design patterns and abstractions when they solve a specific domain or technical problem.

## Coding standards

Follow the [coding standards](coding-standards.md) for readability, comments, PHP usage, typing, and naming.

## Input validation and failure handling

- Validate and convert external input at system boundaries; strict typing does not replace runtime validation of untrusted data.
- Reject invalid input, unsupported operations, and violated preconditions before producing side effects. Report failures as soon as they are detected; never swallow them or continue with invalid state.

## Framework independence

- Keep the domain and application layers framework-agnostic. Business rules and use-case coordination must not depend on Laravel, Eloquent, facades, HTTP requests, or queue implementations.
- Use plain PHP objects in the core and explicit ports for dependencies that cross its boundary. Put framework integration, dependency injection configuration, persistence, and transport in adapters and the composition root. Adapters should use the framework's native capabilities and conventions.

## Domain-driven design

Follow the [DDD rules](ddd.md) for modeling terminology, aggregate design, and the placement of business behavior. They use Vaughn Vernon's interpretation of DDD and DDD Crew's collaborative modeling tools. Use the [domain dictionary](dictionary.md) for business terminology in code, tests, APIs, events, and documentation. ADRs record local implementation compromises.

## Money and exact arithmetic

- Never use `float` for monetary values or financial calculations. This includes intermediate calculations, comparisons, persistence, and serialization.
- Use appropriate Money and exact-arithmetic libraries for monetary modeling and calculations. Select compatible libraries and document the decision in an ADR; do not implement ad hoc floating-point fixes. [ADR-0005](ADR/adr-0005-money-and-exact-arithmetic-with-brick.md) selects `brick/money` with `brick/math` and sets their scales, rounding, and representations.
- Model money as an amount together with its currency. Define precision, scale, rounding mode, and rounding boundaries explicitly for each operation, including allocation and currency conversion.
- Preserve exact values across boundaries using decimal strings or integer minor units where appropriate. Use exact database types, with no conversion through `float` when reading, writing, or formatting values.

## Ports and adapters

- Use hexagonal architecture (ports and adapters).
- Define ports at the application or domain boundary for interactions with external systems.
- Implement those ports through infrastructure adapters, including persistence and integrations with the analytics application.
- Keep HTTP controllers, console commands, and message consumers as inbound adapters that invoke application use cases.
- Keep controllers thin: accept and validate transport input, translate it into typed application input, invoke a use case, and map its result to a response. Business rules, persistence operations, and orchestration belong behind the application boundary.

## Directory structure and layers

- Organize source code into four architectural layers: `Infrastructure`, `Ui`, `Application`, and `Domain`. Directory names, grouping, and namespaces must show each class's responsibility.
- Keep domain models, invariants, domain services, and domain events in `Domain`.
- Keep use cases, command and query handlers, orchestrators, and application ports in `Application`.
- Keep user-interface controllers, interactive components, and presentation logic in `Ui`, acting as inbound adapters. This layer covers the GUI, HTTP APIs, and console entry points.
- Keep persistence, messaging, external integrations, and framework wiring in `Infrastructure`.
- Apply the same layer separation within each bounded context.
- Dependencies must point inward: `Ui` and `Infrastructure` may depend on `Application` and `Domain`; `Application` may depend on `Domain`; `Domain` must not depend on the other layers. `Ui` must not depend directly on `Infrastructure`, except for Livewire components reading through read models ([CQRS](#cqrs)). Compose adapters through the container. Framework wiring in the composition root may reference concrete adapters to register them; ordinary adapter code must not use this exception to bypass application ports.
- Enforce layer boundaries and dependency directions with Deptrac across all application-owned source code. Its rules must keep framework and infrastructure dependencies out of the core and cover bounded-context boundaries. Deptrac cannot resolve an unqualified function name inside a namespace, so a PHPStan check keeps functions from installed packages out of the core. Require both checks in CI and fail the build on violations. Update the configuration as the code evolves.
- Resolve forbidden dependencies. Any necessary exclusion or baseline entry must be narrowly scoped, justified, and recorded in an ADR.

Use the following target layout. Names in braces are placeholders; create optional elements only when a use case requires them. Transaction boundaries follow aggregates and use cases, not this layout.

```text
src/{BoundedContext}/
├── Application/
│   ├── {Aggregate}/
│   │   ├── Command/
│   │   │   └── {Action}/
│   │   │       ├── {Action}Command.php
│   │   │       └── {Action}CommandHandler.php
│   │   ├── DomainEventHandler/
│   │   │   └── {Event}{Reaction}Handler.php
│   │   └── Query/
│   │       ├── {Aggregate}QueryInterface.php
│   │       └── Dto/
│   │           └── {Aggregate}Dto.php
│   ├── Audit/
│   │   ├── AuditContext.php
│   │   └── AuditRecordDto.php
│   ├── IntegrationEvent/
│   │   └── {Aggregate}{PastTenseVerb}IntegrationEvent.php
│   ├── IntegrationEventSubscriber/
│   │   └── {Event}Subscriber.php
│   ├── Port/
│   │   ├── CommandBusInterface.php
│   │   ├── CommandInterface.php
│   │   ├── TransactionManagerInterface.php
│   │   ├── DomainEventBusInterface.php
│   │   ├── IntegrationEventPublisherInterface.php
│   │   └── AuditTrailInterface.php
│   └── Workflow/
│       └── {Process}/
│           ├── {Process}Orchestrator.php
│           └── {Process}StoreInterface.php
├── Domain/
│   ├── DomainEventRecorderInterface.php
│   └── {Aggregate}/
│       ├── {Aggregate}.php
│       ├── Dto/
│       │   └── {Aggregate}StateDto.php
│       ├── Entity/
│       │   └── {ChildEntity}.php
│       ├── ValueObject/
│       │   └── {Aggregate}Id.php
│       ├── Enum/
│       │   └── {Concept}.php
│       ├── Event/
│       │   └── {Aggregate}{PastTenseVerb}.php
│       ├── Exception/
│       │   └── {Rule}Exception.php
│       ├── Factory/
│       │   ├── {Aggregate}FactoryInterface.php
│       │   └── {Aggregate}Factory.php
│       └── Repository/
│           ├── {Aggregate}RepositoryInterface.php
│           └── Exception/
│               └── {Aggregate}DoesNotExistException.php
├── Infrastructure/
│   ├── {Aggregate}/
│   │   ├── {Aggregate}Query.php
│   │   ├── {Aggregate}Repository.php
│   │   ├── Eloquent/
│   │   │   ├── {Aggregate}Model.php
│   │   │   └── {ChildEntity}Model.php
│   │   └── ReadModel/
│   │       └── {Name}ReadModel.php
│   ├── Persistence/
│   │   └── LaravelTransactionManager.php
│   ├── Audit/
│   │   └── PostgresAuditTrail.php
│   ├── Messaging/
│   │   ├── LaravelCommandBus.php
│   │   ├── CommandTransactionMiddleware.php
│   │   ├── InMemoryDomainEventRecorder.php
│   │   ├── LaravelDomainEventBus.php
│   │   ├── Inbox/
│   │   ├── Outbox/
│   │   └── Jobs/
│   ├── Workflow/
│   │   └── {Process}Store.php
│   ├── Providers/
│   │   └── {BoundedContext}ServiceProvider.php
│   └── Resources/
│       ├── config.php
│       └── Migrations/
│           └── {yyyy_mm_dd_hhmmss}_create_{context}_{table}_table.php
└── Ui/
    ├── Http/
    │   ├── Api/
    │   │   └── {Aggregate}Controller.php
    │   ├── Web/
    │   │   └── {Aggregate}Controller.php
    │   ├── Request/
    │   │   └── {Action}Request.php
    │   └── routes.php
    ├── Input/
    │   └── {Action}InputDto.php
    ├── Livewire/
    │   └── {Component}.php
    ├── Messaging/
    │   └── {Message}Consumer.php
    └── ConsoleCommands/
        └── {Action}{Aggregate}Command.php
```

Application commands and domain factories are plain PHP objects. Console commands, queued jobs, HTTP requests, and Eloquent factories are framework adapters. Store persisted workflow state through its own model and port when needed; keep it separate from the orchestrator, which is not an aggregate.

### Laravel integration

- Composer maps `"TradeManeuver\\": "src/"` alongside `App\\`. Context classes use namespaces such as `TradeManeuver\Trading\Domain\Order`. Laravel supports this organization through autoloading; see its [directory structure documentation](https://laravel.com/framework/docs/13.x/structure#introduction).
- Keep the standard root `bootstrap/`, `config/`, `routes/`, `resources/`, `database/`, `storage/`, and `tests/` directories. Context migrations may live under the context, while framework-owned migrations remain under `database/migrations`. Keep Blade templates under `resources/views/{context}/`, and tests under `tests/Unit/{BoundedContext}/` and `tests/Feature/{BoundedContext}/`. Browser tests and their Playwright configuration live in `tests/Browser/`.
- Register each context provider in `bootstrap/providers.php`. Bind interfaces and configure plain PHP handlers in `register()`; register routes, migrations, commands, and listeners in `boot()`. Framework wiring may reference the context's UI classes to register them. See Laravel's [service provider lifecycle](https://laravel.com/framework/docs/13.x/providers).
- Merge context configuration from a PHP array with `mergeConfigFrom()` in `register()`. In `boot()`, load HTTP routes with `loadRoutesFrom()`, migration directories with `loadMigrationsFrom()`, and console command classes with the provider's `commands()` method. Preserve route middleware, authentication, authorization, API versioning, and configuration/route cache compatibility when registering context resources.
- Use native Laravel migrations with timestamped filenames and `up()`/`down()` methods instead of Doctrine-style `Version{timestamp}.php` files. Make migration filenames globally unique across contexts with a context-specific table description, and generate them with Artisan's `--path` option. Store configuration in `config.php`; do not introduce a YAML loader.
- Register custom Livewire components explicitly when Livewire is adopted, using the installed version's supported registration mechanism. Keep Laravel queue contracts and serialization in `Infrastructure/Messaging/Jobs`. Jobs send commands through the command bus or call an orchestrator; they do not invoke application handlers directly. Application commands remain independent of framework job contracts.
- Configure Deptrac for `src/`, the four layers, and individual bounded contexts. Include application-owned code remaining under the existing root namespace. Permit imports of another context's designated public integration contracts only; keep its domain internals and tables private. Allow framework dependencies in adapters and framework bootstrap code, with a separate rule for composition-root registration. Configure the rules between contexts together with the second bounded context.

### Dependency rules

Deptrac enforces these rules for each bounded context, including the root files in the last row. PHPat repeats the rows for `src` as PHPStan rules, because Deptrac misses an enum's `implements` and an attribute on a class constant. A change to a row changes `deptrac.yaml`, the PHPat rules in `tests/Architecture/ArchitectureRules.php`, and this table together. Third-party code means every class outside the project and PHP itself, so a new package's classes stay out of `Domain` and `Application` until the task that adopts the package allows them.

| Layer | May depend on |
| --- | --- |
| `Domain` | The Money library (`Brick\Money` and `Brick\Math`) |
| `Application` | `Domain`, the PSR-20 clock contract (`Psr\Clock`), and the PSR-3 logger contract (`Psr\Log`, [ADR-0006](ADR/adr-0006-trade-signal-contract-validation-and-psr-3-logging.md)) |
| `Ui` | `Application`, `Domain`, the libraries they may use, and third-party code |
| Livewire components in `Ui/Livewire` | The same as `Ui`, and read models |
| `Infrastructure` | `Application`, `Domain`, the libraries they may use, and third-party code |
| Query adapters named `Infrastructure/{Aggregate}/{Aggregate}Query` | The same as `Infrastructure`, and read models |
| Read models in `Infrastructure/{Aggregate}/ReadModel` | Third-party code only |
| The context service provider, the composition root | Every layer of its context, including concrete adapters and `Ui` classes, and third-party code |
| Application code under the root namespace (`app/`, `bootstrap/`, `config/`, `database/`, `routes/`) | The service providers, the libraries above, and third-party code |

`Ui` and `Infrastructure` do not depend on each other, apart from the read model rows for the [CQRS](#cqrs) exception. Livewire components for anything but read models still may not depend on `Infrastructure`, and no other `Infrastructure` class, such as a repository, may depend on a read model.

The demo analytics application has the same rows in its own layers; its `Application` may depend only on its `Domain` and the PSR-20 clock contract. No rule allows a dependency between it and Trading, in either direction. It stands in for an external application and is not a bounded context, so this rule is separate from the rules between contexts.

PHPat also checks class shape in `src`: concrete classes are `final`, interfaces end with `Interface` ([coding standards](coding-standards.md#types-and-naming)), and integration events are `readonly`.

Two PHPat rules keep the reactions to [domain events](#domain-events) in their handlers:

- In Trading's `Application`, only domain event handlers and the handlers of `SetAsideTradeSignalMessageCommand` and `ReceiveTradeSignalCommand` depend on `AuditTrailInterface` and `IntegrationEventPublisherInterface`. These two handlers audit the inbox facts that no aggregate records as a domain event: a message set aside, a duplicate delivery, and a conflicting duplicate.
- Domain event handlers depend on no repository interface, no queue port (`Application/Port/*QueueInterface`), and no `BrokerGatewayInterface`.

A third PHPat rule keeps [transactions](#aggregate-and-transaction-boundaries) in the command bus: only `CommandTransactionMiddleware`, its adapter `LaravelTransactionManager`, and `TradingServiceProvider` depend on `TransactionManagerInterface`. A fourth keeps the dispatch of [domain events](#domain-events) there as well: only `CommandTransactionMiddleware`, its adapter `LaravelDomainEventBus`, and `TradingServiceProvider` depend on `DomainEventBusInterface`.

PHPStan, through the `spaze/phpstan-disallowed-calls` extension, enforces four rules that Deptrac and PHPat cannot:

- `Domain` and `Application` call no function from an installed package.
- Only repository implementations and tests call an aggregate's `state()` ([Persistence and Eloquent](#persistence-and-eloquent)).
- Only repository implementations and tests call an aggregate's `fromStoredState()`.
- Only `LaravelTransactionManager` and tests call `transaction()`, `beginTransaction()`, `commit()`, or `rollBack()` on a database connection, including through the `DB` facade.

No tool detects a global function of the project called unqualified from another layer, or a call through a callable whose name PHPStan cannot determine. Reviewers check these by hand. Deptrac checks who depends on read models, not that they refuse writes; tests prove that.

## GUI approach

- Build the GUI from server-rendered views and interactive components, using Laravel tools such as Livewire (the Laravel counterpart of Symfony UX).
- Keep GUI components focused on presentation, user interaction, and invoking application use cases. Business rules belong in the domain; the application layer coordinates workflows.
- Send state-changing actions through application command handlers and retrieve display data through the simplified read side, without a query bus.

## REST API approach

- For a complex REST API, assess API Platform against the project's requirements, installed package versions, and architectural boundaries. Record an adoption decision and its trade-offs in an ADR.
- Keep API framework code in adapters. Route operations through application use cases and the simplified read side.

## Security by design

- Design and build the architecture to resist the risks listed in the current [OWASP Top 10](https://top10.owasp.org/) across GUI, APIs, message consumers, integrations, and deployment configuration.
- Define trust boundaries explicitly, validate untrusted input, and enforce authentication and authorization for every protected operation, including background execution. Apply least privilege and deny access by default.
- Use parameterized database access, context-appropriate output escaping, CSRF protection for browser actions, secure secret management, and appropriate cryptographic controls.
- Address insecure design, unsafe configuration, dependency and supply-chain risks, and software and data integrity throughout development and deployment.
- Handle exceptional conditions safely, avoid exposing sensitive information in errors or logs, and log and alert on security events with enough detail to act on them.
- Review security-sensitive design decisions and verify relevant controls through focused tests and security checks as part of delivery.

## Logging and auditability

Keep a durable history of each trade signal's processing, state transitions, outcomes, and failures.

- Produce structured logs for workflow progress, significant decisions, external interactions, retries, concurrency conflicts, and errors. Use consistent severity levels and include actionable failure context.
- Propagate correlation and causation identifiers across requests, commands, domain events, queued jobs, and external calls. Include trade signal, order, broker order, and idempotency identifiers where relevant so that one operation can be traced end to end.
- Record errors with their cause and exception context. Distinguish expected business rejections from infrastructure failures, report failures to the responsible caller or orchestrator, and avoid logging the same exception at every layer.
- Keep a durable audit trail separate from diagnostic log streams. Record who or what initiated an action, when it occurred, the affected entity, the state transition, and the outcome, including retries and duplicate handling where relevant.
- Make audit records append-only and protect them against unauthorized modification or deletion. Commit audit records atomically with local business changes. If audit records are delivered to a separate system, commit publication intent through an outbox and require durable acceptance and recovery under the receiver contract.
- Define retention and access policies for logs and audit records. Redact credentials, tokens, and sensitive payload fields while retaining enough context to investigate incidents and reconcile execution outcomes.

## Architecture decision records

- Record detailed architectural decisions as Architecture Decision Records (ADRs) in `docs/ADR`, in English.
- Give each ADR a sequential identifier and descriptive filename, such as `docs/ADR/adr-0001-domain-independence-from-eloquent.md`.
- Describe the context, decision, status, alternatives considered, and consequences, including relevant trade-offs, security concerns, and operational effects.
- Link related and superseding ADRs. Preserve the history of accepted decisions and mark superseded records explicitly rather than silently rewriting them.

## Persistence and Eloquent

Keep domain aggregates separate from Eloquent persistence models, with explicit repository mapping, as decided in [ADR-0001](ADR/adr-0001-domain-independence-from-eloquent.md). The cost of this separation is manual mapping.

Map aggregates through `id()` and the immutable `state(): {Aggregate}StateDto` contract defined in [ADR-0002](ADR/adr-0002-aggregate-state-for-eloquent-persistence.md). [ddd.md](ddd.md#encapsulation-and-the-persistence-compromise) sets the encapsulation rules for this contract.

Repositories rebuild an aggregate from its stored state with `fromStoredState()`, which refuses a state that the aggregate's behavior never produces. PHPStan checks enforce the rules that only repository implementations and tests call `state()` and `fromStoredState()`, for every aggregate in a context's `Domain` namespace, and report any other call ([dependency rules](#dependency-rules)).

- Use Eloquent's native Active Record pattern for persistence models.
- Keep Eloquent models and their persistence behavior in infrastructure adapters, behind the core's ports. Domain objects and application contracts must not expose Eloquent models, builders, or collections. Read models for Livewire are the one exception to placement behind a port ([CQRS](#cqrs)).
- Use Eloquent relationships, scopes, casts, and transactions where appropriate within those adapters.
- Do not replace Eloquent with Doctrine or introduce a custom Data Mapper architecture to enforce framework independence.
- Use repositories and native Eloquent models to reconstitute aggregates and persist root and child state consistently. [ddd.md](ddd.md#encapsulation-and-the-persistence-compromise) defines what reconstitution may do.
- Expose write access through aggregate-root repositories, not repositories for each child entity. Do not let controllers, query adapters, model observers, relationship cascades, or bulk updates bypass aggregate invariants or concurrency protection. Eloquent lifecycle events are not substitutes for domain events.

## CQRS

- Separate commands that change state from queries that retrieve data.
- Execute commands through application command handlers; domain behavior enforces invariants.
- Keep the read side simple: invoke query services or query handlers directly, without a query bus.
- Let read implementations retrieve projections or read models through infrastructure adapters without reconstructing aggregates solely for display.
- Livewire components may read directly through read-only Eloquent read models in `Infrastructure/{Aggregate}/ReadModel`, as decided in [ADR-0004](ADR/adr-0004-livewire-eloquent-read-models.md). Only `Ui/Livewire` and query adapters may depend on read models. A read model is separate from the write-side model and refuses every write, including writes through its query builder: the write throws an exception and changes nothing.
- Livewire components obtain read models in `render()` or a computed property and keep none in public properties, because Livewire serializes public properties into the snapshot it sends to the browser.
- Other consumers, such as HTTP APIs, console commands, and orchestrators, use `{Aggregate}QueryInterface` and DTOs.
- Queries must not change business state. Separate read and write models do not require separate databases.
- Read DTOs and projections may combine data within a context without loading aggregates, but may be stale. Never use a projection as the authoritative basis for a write-side invariant; reload and validate the relevant aggregate within the command's consistency boundary.

## Aggregate and transaction boundaries

Follow Vaughn Vernon's approach: model actual invariants, keep aggregates small, reference other aggregates by identity, and use eventual consistency between independent aggregates.

- A state-changing command changes one business aggregate instance per transaction, under the [aggregate design rules](ddd.md#aggregate-design-following-vernon).
- The command bus's middleware defines the transaction of each command, one transaction per command, and only the middleware uses `TransactionManagerInterface` ([ADR-0008](ADR/adr-0008-command-bus-with-transaction-and-domain-event-middleware.md)). The infrastructure implementation uses a specific Laravel PostgreSQL connection's `transaction()` method. A process that needs several transactions is an orchestrator that sends one command per step. Repositories participate in that transaction and must not independently commit partial changes.
- Commit aggregate changes, the command/inbox processing outcome, audit records, and outbox entries on the same database connection in one transaction. These supporting records do not represent additional business aggregates. An exception must roll back all of them; using the same PostgreSQL server through different connections is not sufficient for atomicity.
- After rollback, record terminal rejections or failed attempts in a separate transaction where an audit record is required. Persist a terminal rejection together with its deduplication outcome so that a duplicate receives the same result. Do not report rolled-back business changes as committed or mark a retryable failure as successfully processed.
- Keep references to other aggregates as typed identifiers. Do not traverse Eloquent relationships to mutate a different aggregate in the same operation. Cross-context interactions use explicit application/integration contracts.
- Persist workflow progress in its own consistency boundary and exchange durable commands and outcomes. Each command has its own transaction; do not wrap the orchestrator and all participating aggregates in one outer transaction or let synchronous event handlers expand a command's write boundary.
- Separate remote execution from local database transactions. Commit intent, invoke the external system with a stable idempotency key, and record the confirmed or uncertain result in a later transaction. Provide reconciliation and compensation; a local rollback cannot undo a remote action.

For example, if two trade signals each reserve 70 units from 100 available, both may pass a preliminary read. The authoritative reservation must enforce the available-quantity invariant in one protected aggregate boundary. Once one reservation commits, the competing attempt must reload state and reject the reservation that would exceed the limit. Eventual consistency between separate trade signals cannot by itself enforce that limit.

## Domain events and integration events

Separate internal business facts from public integration contracts, so the domain model can change while communication with consumers, including the analytics application, stays stable.

### Domain events

- Define immutable, typed events in `Domain/{Aggregate}/Event`, with names describing completed business facts and payloads that may contain domain value objects. Keep them independent of Laravel and transport mechanisms.
- Aggregate behavior records each event when the change happens, through `DomainEventRecorderInterface`, a port at the root of the context's `Domain`. Each operation or named constructor that records an event takes the recorder as its last argument, and aggregates keep no event buffer. Rebuilding an aggregate from stored state records nothing.
- The command bus's middleware dispatches the events a command recorded synchronously, within the command's transaction, through `DomainEventBusInterface`, implemented by an infrastructure adapter, with the command's `AuditContext` ([ADR-0008](ADR/adr-0008-command-bus-with-transaction-and-domain-event-middleware.md)). The recorder's adapter keeps one frame of events per command and refuses an event recorded while no command runs.
- Local handlers live in `Application/{Aggregate}/DomainEventHandler/{Event}{Reaction}Handler.php`, one event per handler, and the bounded context's service provider registers them in the order the bus calls them. Each dispatch carries an `AuditContext` with the audit actor and the audit values that the command carries but the events do not, such as message metadata or an operator's note. The events keep only domain facts. [ADR-0007](ADR/adr-0007-domain-event-bus-with-its-own-laravel-dispatcher.md) records why the bus has a Laravel dispatcher of its own and what the context may hold.
- Local application handlers may translate events into integration contracts, write transactional audit records, and log. They must not load or modify aggregates, queue jobs, perform remote calls, or use queued listeners. Workflow steps, such as queuing the next step of a process, stay explicit calls in the use case. A handler failure before commit rolls back the local transaction.
- Domain events are internal, in-process contracts. Dispatching them does not itself provide durable delivery or prove that the enclosing transaction committed.

### Integration events

- Define immutable, versioned public contracts in `Application/IntegrationEvent`. Use explicit serializable payloads with stable event identities, occurrence timestamps, correlation and causation identifiers, and relevant business data. Do not serialize domain objects or Eloquent models as public contracts.
- Translate domain events in the application layer when consumers need the information.
- Publish through `IntegrationEventPublisherInterface`. Its infrastructure implementation records publication intent in the transactional outbox on the same connection and transaction as the aggregate change; it does not invoke remote consumers inline.
- Transport adapters handle external delivery through the receiver's public contract; services must not share queue tables. Keep subscribers in `Application/IntegrationEventSubscriber` framework-independent; infrastructure jobs adapt delivery to those subscribers.
- Preserve explicit orchestration: subscribers invoke defined use cases or orchestrators in separate transactions. Listener chains must not implicitly define business workflows. Delivery, duplicate handling, and receiver obligations follow the reliable messaging rules below.

## PostgreSQL-backed queues

Use PostgreSQL for internal Laravel jobs, including local dispatch of committed outgoing messages and processing of incoming messages. Use RabbitMQ for external signal and result messaging, as selected in [ADR-0003](ADR/adr-0003-rabbitmq-for-integration-messaging.md).

- Keep enqueueing, reservation, acknowledgement, retry, and failed-job handling in infrastructure adapters; the core must remain independent of queue implementation details.
- Run a recoverable dispatcher for committed outbox entries, preserving message identities across enqueue attempts. Workers must process committed state and safely handle retries and concurrent delivery under the reliable messaging rules below.
- Decide enqueue transaction behavior explicitly. The database queue uses `after_commit=false`, so an insertion on the same connection inside the business transaction can be atomic with it. Inserts through another connection are outside that transaction. Laravel's `after_commit=true` or `afterCommit()` defers dispatch, but a process crash after commit can still prevent dispatch. Required publication must use a durable outbox and recoverable dispatcher, since an in-memory after-commit callback cannot survive that crash. See [jobs and database transactions](https://laravel.com/framework/docs/13.x/queues#jobs-and-database-transactions).

## Idempotency and reliable messaging

Retries, duplicate messages, timeouts, and restarts must not repeat business effects. A transactional Outbox makes outgoing messages durable and retryable. Receivers need deduplication to prevent repeated execution and recovery to finish interrupted processing. An Outbox alone guarantees neither completion nor exactly-once effects.

- Give each retryable operation an idempotency key with a defined scope and retention period. Store its processing state and result durably. Return the stored result for completed duplicates; reject the same key with a different payload. New trade signals need new keys.
- Enforce key uniqueness atomically in PostgreSQL. Scope trade signal keys by the agreed business boundary, and inbox entries by consumer and message identity. A lookup before insertion cannot prevent concurrent duplicates.
- Use an Inbox for receivers we control when durable deduplication is needed. Commit the processing result with the business changes. If intake and execution are separate, acknowledge acceptance only after durably storing the message and responsibility for processing it. Acknowledge completion only after committing the result, and keep pending entries recoverable.
- Use a transactional Outbox whenever a state change must produce an outgoing message, following the atomic write rules above. Publish committed entries through a recoverable dispatcher.
- Expect at-least-once delivery, duplicate publication, and out-of-order messages. Define retry limits, retention, terminal failure handling, and recovery. Retries cannot guarantee success if a receiver stays unavailable or rejects a message. Delivery failures after commit require recovery or compensation; they cannot roll back the business change.
- Document and verify external receivers' guarantees. Track publication, durable acceptance, and business completion separately. Completion requires an explicit result or status contract.
- Pass stable idempotency keys to external systems where supported. Resolve an uncertain outcome before retrying an irreversible action. If the receiver offers neither deduplication nor reliable status checks, stop automatic retries and require explicit recovery.

## Concurrency control

Choose locking for each invariant based on how often operations conflict, the consistency needed, and the cost of a conflict.

- Use optimistic locking when conflicts are rare. Atomically update by aggregate identity and expected version, increment the version, and require exactly one affected row. Zero rows means a conflict: reject the operation or reload and re-evaluate it before retrying. Eloquent `save()` does not perform this check automatically, and `updated_at` alone is insufficient.
- Use pessimistic locking when operations need exclusive access to shared state. Lock the aggregate root before loading decision-making state. Every writer must follow this protocol. Keep transactions short, acquire locks in a consistent order, and release them before remote calls.
- Load a consistent snapshot of the root and its children before checking domain rules. PostgreSQL's default Read Committed isolation can return different committed versions across reads. For optimistic loading, read the root version before and after loading children; reload if it changed, and use the original version for the write. A suitable transaction snapshot is another option. Repositories must load all required state; domain behavior must not rely on Eloquent lazy loading or stale cached snapshots.
- Every write affecting an invariant must update the root version or lock the root, including child-only updates and inserts. Save root and child changes in one transaction. A failed version check must roll back child changes and outbox records too.
- Enforce uniqueness and integrity constraints in the database. Application checks followed by unprotected writes and process-local locks cannot protect concurrent workers or service instances.
- For competing inserts or limits across rows, choose a unique/exclusion constraint, a lock on a stable owning aggregate row, an atomic conditional update, or serializable isolation with whole-transaction retries. Row locks and isolation alone do not automatically protect conditions over sets of rows or rows that do not yet exist. Document the choice for each invariant; see PostgreSQL's [isolation](https://www.postgresql.org/docs/18/transaction-iso.html) and [locking](https://www.postgresql.org/docs/18/explicit-locking.html) documentation.
- Handle deadlocks, lock timeouts, and version conflicts explicitly. Limit retries and keep every attempt idempotent. Laravel can retry supported database concurrency errors, but application version conflicts need explicit handling. A retry reruns the whole command in the command bus's middleware, so every attempt loads or creates a fresh aggregate and starts an empty frame of recorded events; never reuse mutated objects or make remote calls inside a retried callback. See [transaction retries](https://laravel.com/framework/docs/13.x/database#handling-deadlocks).

### Required consistency verification

Follow [testing-strategy.md](testing-strategy.md) for the test pyramid, PHPUnit coverage, Behat/Gherkin flows, mutation testing, and planned contract/E2E tests.

Before delivering a write use case, run the consistency checks listed under [Real infrastructure and failure testing](testing-strategy.md#real-infrastructure-and-failure-testing). Adapter registration must also work with cached routes and configuration, as [Laravel integration](#laravel-integration) requires.

## Explicit orchestration

- Use application orchestrators or process managers as the default for multi-step business workflows. Keep workflow order, state transitions, retries, timeouts, and compensation visible in the orchestrator.
- Coordinate participants through ports and application use cases. Domain behavior enforces business invariants.
- Persist workflow progress when execution spans messages, external calls, or process restarts. Make each step and recovery action idempotent.
- Use events to communicate facts and outcomes without turning implicit listener chains into the workflow's control flow.

## Twelve-Factor App

Apply the twelve factors to deployment and operations:

1. Codebase: Maintain one codebase in version control, with multiple deployments.
2. Dependencies: Explicitly declare and isolate dependencies.
3. Config: Store deployment-specific configuration in the environment.
4. Backing services: Treat databases, queues, and other backing services as attached resources.
5. Build, release, run: Keep build, release, and runtime stages separate.
6. Processes: Run stateless processes and store durable state in backing services.
7. Port binding: Expose HTTP through a bound port with explicitly declared server dependencies. The local Compose environment uses Nginx and PHP-FPM; production must define its own complete serving stack.
8. Concurrency: Scale web and worker processes independently.
9. Disposability: Support fast startup and graceful shutdown, including safe handling of interrupted work.
10. Dev/prod parity: Keep development, staging, and production environments as similar as possible.
11. Logs: Treat logs as event streams and let the runtime environment collect and route them.
12. Admin processes: Run administrative and maintenance tasks as one-off processes using the same release and configuration as the service.

## Microservice boundaries and integration

- Keep the service independently deployable, with a focused execution responsibility and ownership of its data.
- Integrate with the analytics application through explicit, versioned contracts and ports; do not share databases or internal domain models.
- The analytics application owns analytical decisions; this service owns execution validity and its domain invariants.
- Trace trade signals and their orders through logs and audit records, and apply the idempotency and recovery rules above to prevent repeated execution.
- Expose order status, signal outcomes, and failures through defined integration contracts.
