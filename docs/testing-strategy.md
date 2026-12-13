# Testing strategy

Test observable business behavior against the modeling rules in [ddd.md](ddd.md) and the guarantees in [architecture.md](architecture.md), including retries, concurrency, and partial failure. These rules describe the target strategy. The tests and the done tasks show what is implemented, and items marked Planned name tools that are not in place yet.

## Test pyramid

Build a test pyramid with a broad base of fast PHPUnit unit tests, focused integration coverage, and a small set of complete system journeys at the top. Place each assertion at the lowest level that can prove the required behavior; avoid repeating the same cases across every level.

| Scope | Tool | Purpose | Target adoption |
| --- | --- | --- | --- |
| Unit tests: broad base | PHPUnit | Domain behavior, invariants, value objects, and isolated application logic | Required |
| Focused technical integration tests | PHPUnit | Repository mapping, PostgreSQL transactions, adapters, and messaging mechanisms | Required |
| Business-flow integration scenarios | Behat and Gherkin | Real flows through the application and its local infrastructure | Required |
| Browser tests | Playwright | JavaScript behavior and the look of GUI pages compared with the mockup, in Chromium against the local Compose environment | Required for GUI changes |
| Contract tests at integration boundaries | Tool to be selected | Compatibility between this service, the analytics application, and other providers or consumers | Planned |
| Small E2E suite: pyramid top | Tool to be selected | Critical journeys through a deployed system, including browser interaction where applicable | Planned |

The planned contract tools and the E2E suite against a deployed system are not in place. Infection uses mutation testing to check whether the tests at the covered levels of the pyramid detect changes in behavior.

## Seams

A seam is the public interface a test works through: the test supplies input and observes behavior there, without reaching into the internals, so the internals can change without breaking the test. Michael Feathers' *Working Effectively with Legacy Code* uses the term differently, for a place where behavior can be changed without editing the code there. Tests use these kinds of seam:

- The application boundary of a bounded context: Behat scenarios and PHPUnit application tests.
- The public behavior of an aggregate or value object: domain unit tests, without Laravel or a database.
- An adapter or project tool at its own boundary, with its real infrastructure: focused integration and feature tests. Business rules stay at the two seams above.
- The GUI of the locally running application in a real browser: browser tests.
- Planned: the boundary between two systems for contract tests, and a deployed system's public interfaces for E2E tests.

At the application boundary, substitute only ports to what the test cannot control, such as external systems and time. Everything the context owns runs for real.

A task names its concrete ports and adapters. A new port, adapter, or bounded context uses these kinds without further confirmation. A new kind of seam needs the project owner's confirmation and an update here.

## PHPUnit

- Use PHPUnit as the PHP test framework. Keep domain unit tests independent of Laravel and the database.
- Test valid and rejected state transitions, boundary values, exact monetary calculations, and the immutability of value objects and aggregate state DTOs. Assert meaningful outcomes rather than private implementation details.
- Use isolated application tests for orchestration decisions and failure handling, substituting dependencies at explicit ports where appropriate.
- Use focused PHPUnit integration tests for infrastructure behavior that needs a real implementation: Eloquent/domain mapping, reconstitution, constraints, locking, transaction rollback, Inbox/Outbox atomicity, and queue processing. Verify that reconstitution preserves stored values without emitting new domain events or reapplying current eligibility policies to historical actions. Mocked database calls cannot establish these guarantees.
- Use existing factories and domain builders for setup. Add dedicated mapping tests when round-trip behavior is non-trivial or no meaningful integration test already exercises it.

## Behat and Gherkin business flows

Use Behat to execute integration scenarios written in [Gherkin](https://docs.behat.org/en/latest/user_guide/features_scenarios.html). Scenarios describe real business flows and observable outcomes in the ubiquitous language.

- Cover request-driven business flows through Behat integration scenarios. Keep focused PHPUnit tests for transport concerns such as authentication, authorization, input validation, and response mapping where needed, without duplicating the business-flow suite.
- Exercise the real application wiring, use cases, domain model, and local PostgreSQL infrastructure. Framework bootstrapping and request helpers may be used behind context steps; the use-case handlers must run their real implementations.
- Use `Given` to establish business state through application commands or domain factories, `When` to perform the relevant public action, and `Then` to verify results through queries, responses, and observable integration outcomes.
- Keep steps readable and reusable. Use business aliases rather than raw identifiers, and keep framework, database, and transport details inside step implementations.
- Cover successful execution, signal rejections and declines, duplicate trade signals, retries, and recoverable failures. The most detailed concurrency interleavings belong in focused integration tests.
- Replace uncontrolled external systems with deterministic test adapters or test servers. A scenario using such replacements is local integration coverage; deployed cross-system E2E coverage is planned separately.

For example:

```gherkin
Feature: Idempotent trade signals
  Scenario: Redelivery does not repeat a filled order
    Given a trade signal named "purchase" has ended with an order fill
    When the analytics application redelivers the same trade signal
    Then the stored signal outcome is returned
    And no additional order is submitted to the broker
    And the duplicate delivery is traceable in the audit history
```

## Test naming

Tools enforce the form of PHPUnit test method names:

- php-cs-fixer, which `composer cs:check` runs in CI, applies `php_unit_test_annotation` with `style: prefix`, so a test method starts with `test_`, and `php_unit_method_casing` with `case: snake_case`.
- PHPUnit tests use no `#[Test]` attribute. php-cs-fixer checks only `@test` docblocks, so a method marked with the attribute but without the `test_` prefix would pass it. The `disallowedAttributes` entry for `PHPUnit\Framework\Attributes\Test` in `phpstan.neon.dist` reports the attribute.

No fixer checks the content of a name:

- A PHPUnit test method name, after `test_`, is a sentence that states the behavior in domain terms, for example `test_a_message_without_an_id_is_not_processable_and_audited`.
- A Behat `Feature` names the capability, for example "Trade signal intake".
- A `Scenario` is a declarative sentence that states the behavior, for example "A trade signal without a required field is rejected".

## Real infrastructure and failure testing

- Run persistence and messaging integration tests against a separate PostgreSQL test database and the separate `trade-maneuver-testing` RabbitMQ vhost. Isolate test data and keep tests deterministic.
- Use independent database connections and controlled interleavings to verify concurrency, including changes between root and child reads. Commit setup data before workers use it, and clean up records committed by every connection. A test wrapped in one connection's transaction cannot prove concurrent-worker behavior.
- Exercise the PostgreSQL-backed queue when testing queue and worker guarantees. These tests configure the database driver explicitly, because the `sync` driver set in `phpunit.xml` runs jobs inline and proves none of these guarantees.
- Distinguish durable receiver acceptance from business completion. Verify idempotency and reconciliation for uncertain external outcomes rather than assuming that an acknowledgement or an outbox record proves successful processing.

Before delivering a write use case, verify that:

- Domain tests reject invalid transitions and validate invariants, reconstitution, and value objects.
- PostgreSQL tests use independent connections and controlled operation ordering to cover inconsistent root/child reads, stale versions, child-only changes, competing inserts, pessimistic locks, and applicable deadlock/serialization retries.
- Failure tests confirm that aggregate, inbox, audit, and outbox writes roll back together, that terminal rejections retain a deduplicated outcome after rollback, and that concurrent duplicate trade signals cause one business effect.
- Recovery tests cover crashes between commit and publication, duplicate and out-of-order messages, receiver failure before acknowledgement, lost acknowledgements, acceptance without completion, accepted but unprocessed inbox entries, recovery after worker failure, workflow restarts, and uncertain external outcomes.
- Deptrac, as a separate automated quality check, rejects forbidden layer and context dependencies.

## Mutation testing with Infection

- Use Infection as the required mutation-testing tool alongside PHPUnit. It introduces controlled changes into code to check whether the tests detect them; see the [Infection guide](https://infection.github.io/guide/).
- Prioritize domain rules, boundary conditions, monetary calculations, and application decisions. Run the relevant passing test suite before evaluating mutations.
- Investigate surviving mutants and improve assertions or missing cases. Review equivalent mutants explicitly rather than adding artificial tests or broad exclusions to improve a score.
- Treat code coverage and mutation results as supporting evidence, not proof of correctness. Establish explicit mutation thresholds in CI as the meaningful suite grows; do not claim guarantees solely from a percentage.
- Pull-request check: PR CI runs Infection on changed lines with the configured thresholds. A surviving mutant on a changed line that PHPUnit covers fails the PR. A PR with no changes in the configured sources, or with changes that generate no mutations, passes.
- Infection runs PHPUnit only, so it does not measure Behat scenarios. The pull-request check ignores lines PHPUnit does not run, because a line only Behat exercises would otherwise fail the PR as untested. Red commits are the evidence for those lines. A line no test exercises also passes this check; the independent review and the full run on `main`, which counts uncovered lines, cover that gap.

## Browser tests with Playwright

Browser tests check what PHP tests cannot: JavaScript behavior in a real browser and the look of a page compared with its page in the mockup in `docs/gui-design/`.

- The tests live in `tests/Browser/` and run with `make e2e`, in Chromium in the official Playwright image, against the application in the `e2e` Compose profile with its own database. [The development reference](development.md#browser-tests) describes the environment.
- A GUI task adds the browser tests of its screens. Keep business rules, validation, and response mapping in the PHP tests; a browser test checks what needs the browser.
- The look of a page and its JavaScript behavior get browser tests, not manual checks. A manual check covers only what the e2e environment cannot reproduce, such as a journey through another system, or a state that the seeded data cannot show, such as a mockup element that counts statuses of later tasks.
- Browser tests get their data from seeders that `bin/e2e` runs after migrating the e2e database. A seeder lives in the Infrastructure layer of its context and creates the data through the application's use cases, so the data meets the same rules as in production. A seeder that needs a value the use case generates, such as a random TOTP secret, substitutes the port that generates it instead of going through the domain model: before it sends the command, it binds in the container an adapter of its own that returns the known value. In the same way, a seeder may substitute a port to an external fact that it must fix while it creates data, such as the trading session calendar: it binds a calendar of its own while it submits the orders it seeds, and the application's own calendar applies again afterwards. Only browser test seeders may bind an interface at runtime in this way, as an exception to the rule that a service provider binds interfaces in `register()` ([Laravel integration](architecture.md#laravel-integration)).
- Content that depends on the time of the run, such as a time left or the time of the last update, stays out of mockup comparisons. Assertions check it, with Playwright's clock where the browser counts time.
- Compare a page with the mockup through `expectToMatchMockup` in `tests/Browser/support/mockup.js`, as a whole page or as one element, in each theme the page has. At most 1% of the pixels may differ, so a small change, such as one wrong color in a small element, can pass. Behavior checks cover what the comparison misses.
- The mockup sets the look, so a mockup change makes the comparison fail until the application follows it.
- A comparison through `expectToMatchMockup` uses a mockup page that shows the element in the same page layout as the application page, such as the panel layout of `start.html`. Text renders differently at another width or position, so the pixels differ even when the look is the same. `foundations.html` describes the shared design and is not a source for these comparisons. When no mockup page shows a state that a task compares, the task's planning or task-change PR adds one.

## Planned contract tests

- Add automated contract tests for trade signal intake, signal outcomes, status APIs, and integration events exchanged with analytics applications, the broker, and other external systems.
- Verify payloads, versions, exact amount representations, error responses, idempotency semantics, and acknowledgement/completion contracts. Verify provider behavior and consumer expectations together.
- Keep compatibility checks independent of full E2E journeys.

## Planned automated E2E tests

- Add a small automated suite covering critical journeys through a deployed test environment, including the actual browser and JavaScript when the GUI requires them.
- Include trade signal submission, operator approval, execution progress, outcome reporting, and recovery journeys across real process boundaries. Use the simulated broker, never a real broker or a live brokerage account.
- Keep E2E coverage focused on wiring and critical user/system journeys; keep detailed business-rule and failure permutations in the faster levels of the pyramid.

## Delivery and adoption

- A change must include tests at the level that proves its behavior, written [test-first](../SDLC.md#test-first-implementation). Run the narrowest relevant tests during development and the applicable automated suites in CI.
- PHPUnit's source coverage, Infection's source directories, and PHPStan's paths include both `app/` and `src/`. A passing run that omits the intended domain and application code provides no evidence about it.
