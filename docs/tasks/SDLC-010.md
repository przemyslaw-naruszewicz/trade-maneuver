---
id: SDLC-010
status: draft
---

# SDLC-010: Compose service and CI run for the simulated broker service

## Goal

TM-020 moves the simulated broker into a separate service and tests its broker gateway adapter against the running service in CI. This task delivers that environment: a Compose service that runs a second instance of this application, reachable only on the Compose network, which `bin/ci` starts so that the PHPUnit tests can reach it. It delivers the tooling and a smoke test; TM-020 writes the service's API and the adapter tests.

## Scope

In scope:

- A Compose service `simulated-broker` that runs the application from the project's PHP image.
- Starting it in `bin/ci`, and the base URL that the tests use to reach it.
- A smoke test.
- [docs/development.md](../development.md#ci-quality-checks).

Out of scope:

- `SimulatedBroker`, its HTTP API, its simulation, its authentication, and its rate limit (TM-020).
- The broker gateway adapter for the service (TM-020).
- A new CI job: the existing `quality` job runs `make ci`, which runs `bin/ci`.
- A real broker in any form.

## Requirements

### Service

- `compose.yaml` adds a service `simulated-broker` that runs the application from the project's PHP image and code and serves it with `php artisan serve` on port 8000. It publishes no host port, so only the Compose network reaches it.
- It cannot read Trade Maneuver's database or RabbitMQ credentials: its container does not see the repository's `.env`, and its environment names only its own SQLite database, in a named volume that only this service mounts.
- A Compose healthcheck calls `/up`, so `docker compose up --wait` waits until the service answers.
- The development stack starts it with the other services.

### CI

- `bin/ci` starts `simulated-broker` together with `postgres` and `rabbitmq` and passes `SIMULATED_BROKER_URL=http://simulated-broker:8000` to the test run. `.env.example` sets the same URL for local runs.
- A PHPUnit smoke test sends `GET /up` to `SIMULATED_BROKER_URL` with Laravel's HTTP client and expects status 200.

### Documentation

- [docs/development.md](../development.md#ci-quality-checks) describes the `simulated-broker` service, how `bin/ci` starts it, and `SIMULATED_BROKER_URL`.

## Decisions

- The service is a second instance of this Laravel application, and TM-020 adds `SimulatedBroker`, a stand-in for an external broker, to it (owner decision, 2026-12-11).
- This task delivers the environment that TM-020's adapter tests need, as the [definition of ready](../../SDLC.md#definition-of-ready) requires for a tool that an AC's verification needs (owner decision, 2026-12-11).
- `php artisan serve` is Laravel's own server. The service answers only the adapter tests and the local flow, so it needs no nginx service of its own.
- The service runs no scheduler, because reading its feed advances the simulated orders (TM-020, owner decision, 2026-12-11).
- The service uses the project's PHP image, which `make scan-images` already scans.

## Constraints

- The change touches `compose.yaml`, `bin/ci`, and `.env.example`, so follow [SDLC §6](../../SDLC.md#changes-to-ci-configuration).
- No new dependencies.

## Acceptance criteria

- [ ] PHPUnit feature test (project tool seam, against the running service): `GET /up` on `SIMULATED_BROKER_URL` answers with status 200.
- [ ] Check shown in the PR with its commands and output: inside the `simulated-broker` container, `.env` of the repository cannot be read and the environment names no Trade Maneuver database or RabbitMQ credentials; `docker compose port simulated-broker 8000` reports no published port.
- [ ] CI check: the PR's GitHub Actions run of `quality` starts `simulated-broker` and passes the smoke test.
- [ ] Documentation check: development.md states the items in Documentation.

## Dependencies

- Blocked by: none.
