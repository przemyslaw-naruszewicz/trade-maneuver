---
id: SDLC-010
status: approved
---

# SDLC-010: Compose service and CI run for the simulated broker service

## Goal

TM-020 moves the simulated broker into a separate service and tests its broker gateway adapter against the running service in CI. This task delivers that environment: Compose services that run a second instance of this application behind its own nginx, reachable only on the Compose network, which `bin/ci` starts so that the PHPUnit tests can reach it. It delivers the tooling and a smoke test; TM-020 writes the service's API and the adapter tests.

## Scope

In scope:

- The Compose services `simulated-broker` and `simulated-broker-nginx`, built from the `x-php` and `x-nginx` anchors.
- Starting it in `bin/ci`, and the base URL that the tests use to reach it.
- A smoke test.
- [docs/development.md](../development.md#ci-quality-checks).

Out of scope:

- `SimulatedBroker`, its HTTP API, its simulation, its authentication, and its rate limit (TM-020).
- The broker gateway adapter for the service (TM-020).
- Which routes each instance of the application registers (TM-020).
- A new CI job: the existing `quality` job runs `make ci`, which runs `bin/ci`.
- A real broker in any form.

## Requirements

### Service

- `compose.yaml` adds a service `simulated-broker` from the `x-php` anchor, which runs the application from the project's PHP image and code under PHP-FPM, and a service `simulated-broker-nginx` from the `x-nginx` anchor, with `PHP_FPM_HOST: simulated-broker`, which serves it on port 80. Neither publishes a host port, so only the Compose network reaches the service.
- The service cannot read Trade Maneuver's database or RabbitMQ credentials: neither of its containers sees the repository's `.env`, and the environment of `simulated-broker` names only its own SQLite database, in a named volume that only this service mounts.
- The healthcheck of the `x-nginx` anchor calls `/up`, so `docker compose up --wait` waits until the service answers.
- The development stack starts it with the other services.

### CI

- `bin/ci` starts `simulated-broker` and `simulated-broker-nginx` together with `postgres` and `rabbitmq` and passes `SIMULATED_BROKER_URL=http://simulated-broker-nginx` to the test run. `.env.example` sets the same URL for local runs.
- A PHPUnit smoke test sends `GET /up` to `SIMULATED_BROKER_URL` with Laravel's HTTP client and expects status 200.

### Documentation

- [docs/development.md](../development.md#ci-quality-checks) describes the `simulated-broker` and `simulated-broker-nginx` services, how `bin/ci` starts them, and `SIMULATED_BROKER_URL`.

## Decisions

- The service is a second instance of this Laravel application, and TM-020 adds `SimulatedBroker`, a stand-in for an external broker, to it (owner decision, 2026-12-11).
- This task delivers the environment that TM-020's adapter tests need, as the [definition of ready](../../SDLC.md#definition-of-ready) requires for a tool that an AC's verification needs (owner decision, 2026-12-11).
- The service is served by PHP-FPM behind nginx, like the application, as architecture.md's consistency rule requires. The nginx template already takes the PHP-FPM host from `PHP_FPM_HOST` (owner decision, 2026-12-11).
- The service runs no scheduler, because reading its feed advances the simulated orders (TM-020, owner decision, 2026-12-11).
- The service uses the project's PHP image and the pinned nginx image, which `make scan-images` already scans.

## Constraints

- The change touches `compose.yaml`, `bin/ci`, and `.env.example`, so follow [SDLC §6](../../SDLC.md#changes-to-ci-configuration).
- No new dependencies.

## Acceptance criteria

- [ ] PHPUnit feature test (project tool seam, against the running service): `GET /up` on `SIMULATED_BROKER_URL` answers with status 200.
- [ ] Check shown in the PR with its commands and output: inside the `simulated-broker` and `simulated-broker-nginx` containers, `.env` of the repository cannot be read, and the environment of `simulated-broker` names no Trade Maneuver database or RabbitMQ credentials; `docker compose port simulated-broker-nginx 80` reports no published port.
- [ ] CI check: the PR's GitHub Actions run of `quality` starts both services and passes the smoke test.
- [ ] Documentation check: development.md states the items in Documentation.

## Dependencies

- Blocked by: none.
