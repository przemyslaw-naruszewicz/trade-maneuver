# Trade Maneuver

> [!IMPORTANT]
> Trade Maneuver is a simulation, built as a portfolio and educational project. Its broker, brokerage accounts, instruments, prices, and amounts are fictional, and so are the trade signals of its local flow. It has no connection to a real market, real funds, or a real brokerage account.

Trade Maneuver will be an execution microservice: it receives trade signals from analytics applications, evaluates them against its domain rules, places orders with a simulated, fictional broker, and reports their outcomes. Integration with a real broker is out of scope. See [the integration overview](docs/integration.md) for an outline of the planned solution.

The stack is Laravel, PHP, and PostgreSQL. Versions are defined in `composer.json`, `compose.yaml`, and `docker/php/Dockerfile`. The local environment runs in Docker Compose; the host only needs Docker with Compose v2+ and a `sh` shell. Make is optional.

## What is simulated

| Element | What it is here |
| --- | --- |
| Trade signals | The local flow gets them from the demo analytics application, a fictional test producer that uses invented values. It has no analytical model and recommends nothing. |
| Instruments | Fictional symbols starting with `DEMO_` on the fictional exchange `DEMO`. A trade signal naming an instrument unknown to the simulated broker is declined. |
| Orders | Simulated orders that reach only the simulated broker. |
| Broker | The simulated broker is the only broker. It imitates order acceptance, fills, rejections, and failures. |
| Brokerage accounts | Fictional accounts at the simulated broker. They hold no real funds and do not correspond to accounts at a real broker. |
| Prices and amounts | Invented. They represent no real money, even where they use a real currency code such as EUR. |

## Disclaimer

This is a portfolio and educational project, published only so that others can read and review the code. It is designed to run only against a simulated, fictional broker and places no real orders. It offers no hosted access, signal feed, or account management to anyone, and it is not intended for use by anyone other than its owner. Do not run it against a live brokerage account.

Nothing in this repository or in the software's output, including trade signals, orders, investment configurations, documentation, and examples, is investment advice, an investment recommendation, or an offer or encouragement to buy, sell, or hold any asset. The trade signals, instruments, prices, and amounts used in this project and its examples are fictional and illustrative only. This project is not a regulated investment service.

Anyone who runs or changes this code despite that does so at their own risk and is solely responsible for their configuration, the resulting orders and outcomes, and compliance with applicable law, tax obligations, and broker terms. Investing involves risk, including the loss of the entire amount invested. Automated execution adds risks such as software defects, misconfiguration, inaccurate data, and broker or network failures.

The software is provided "as is", without warranty of any kind. To the maximum extent permitted by law, its authors are not liable for any loss arising from its use, including losses from orders it places or fails to place.

## First run

```sh
./bin/setup
# or: make setup
```

The script prepares everything the application needs, starts all services, and waits until they are healthy. You can run it again: it keeps the existing application key and the data in the database.

The application runs at http://localhost:8080, and the Laravel health check at http://localhost:8080/up.

If you need different ports, copy `.env.example` to `.env` before starting and change `APP_PORT`, `APP_URL`, `VITE_PORT` or `FORWARD_DB_PORT`. `DB_PORT=5432` is the port inside the Compose network and stays unchanged. `VITE_HOST=localhost` is the host name the browser uses to reach Vite.

## Services

| Container | Purpose | Host access |
| --- | --- | --- |
| `nginx` | HTTP, static files, forwarding requests to PHP-FPM | `127.0.0.1:8080` |
| `app` | PHP-FPM, Artisan, Composer | via Nginx |
| `postgres` | PostgreSQL, persistent `postgres_data` volume | `127.0.0.1:54320` |
| `rabbitmq` | RabbitMQ for trade signals and signal outcomes, persistent `rabbitmq_data` volume | internal |
| `trade-signal-consumer` | `trading:consume-trade-signals`, which consumes trade signals from RabbitMQ | internal |
| `queue` | Separate `queue:work` worker, which also evaluates accepted trade signals, submits approved orders to the simulated broker during a trading session, and publishes signal outcomes from the outbox to RabbitMQ | internal |
| `scheduler` | Separate `schedule:work` process, which also runs the simulated broker's step and, every minute, submits the approved orders that waited for a trading session once it opens | internal |
| `node` | Node.js, Vite with hot reload | `127.0.0.1:5173` |

The project directory is mounted into the containers, so editing PHP does not require rebuilding the image. After changing job code run `docker compose restart queue`; after changing the schedule run `docker compose restart scheduler`; after changing the consumer run `docker compose restart trade-signal-consumer`.

## Everyday work

```sh
make up                       # start services after the first setup
make down                     # stop; keep the database volume
make logs                     # service logs
make shell                    # shell in the PHP container
make migrate                  # run new migrations
make test                     # tests on a separate PostgreSQL database
make build                    # build frontend assets
make format                   # Laravel Pint
make ci                       # complete local CI pipeline in Docker
make ci-lint                  # validate workflows, shell scripts and Compose
make e2e                      # browser tests in a separate environment
```

Without Make, run Artisan and Composer through `docker compose exec app` and npm through `docker compose exec node`. [The development reference](docs/development.md) covers the environment, PostgreSQL, RabbitMQ, failure recovery, and the CI quality checks in more detail.

## Local trade signal flow

The demo analytics application is a fictional stand-in for an analytics application, so the flow can run locally without a real one: its trade signals name fictional instruments on the fictional exchange `DEMO`, carry invented values, and recommend nothing. Its registry entry and producer user exist only in the local and CI configuration.

1. Create the investment configuration that authorizes it:

   ```sh
   docker compose exec app php artisan trading:create-investment-configuration demo-investment \
       --currency=EUR --brokerage-account=DEMO-ACCOUNT-1 --order-amount=200.00 \
       --limit-price-tolerance=1.50 --authorized-analytics-application=demo-analytics
   ```

   The demo analytics application's trade signals address `demo-investment`, the reference set in `DEMO_ANALYTICS_INVESTMENT_CONFIGURATION_REF`.

2. Publish a trade signal:

   ```sh
   docker compose exec app php artisan demo-analytics:publish-trade-signal
   ```

   `--help` lists the options that set each value of the trade signal.

3. Read the signal outcomes:

   ```sh
   docker compose exec app php artisan demo-analytics:read-signal-outcomes
   ```

   The command prints each signal outcome with the trade signal `id`, the outcome, and its details, and then acknowledges it.

Each of these trade signals ends as its comment says. [The contract rules](docs/integration.md#3-contract-tmtrade-signalv1) describe evaluation, and `src/Trading/Infrastructure/Resources/config.php` holds the simulated broker's catalogue of fictional instruments.

```sh
# SignalRejected: the investment configuration does not exist.
docker compose exec app php artisan demo-analytics:publish-trade-signal --investment-configuration-ref=demo-unknown-investment
# SignalDeclined with the reason UnsupportedDirection: Trade Maneuver only buys.
docker compose exec app php artisan demo-analytics:publish-trade-signal --direction=short
# No signal outcome yet: DEMO_A passes evaluation and leads to an order awaiting approval (see Local order execution).
docker compose exec app php artisan demo-analytics:publish-trade-signal --symbol=DEMO_A
# SignalDeclined with the reason OrderAmountTooSmall: at 200.00 EUR and 1.50 %, the limit price 203.00 EUR exceeds the order amount.
docker compose exec app php artisan demo-analytics:publish-trade-signal --symbol=DEMO_A --reference-price=200.00
# SignalDeclined with the reason UnsupportedCurrency: DEMO_G is quoted in USD, the investment configuration in EUR.
docker compose exec app php artisan demo-analytics:publish-trade-signal --symbol=DEMO_G --currency=USD
# SignalDeclined with the reason InstrumentUnavailable: DEMO_H is unavailable.
docker compose exec app php artisan demo-analytics:publish-trade-signal --symbol=DEMO_H
# SignalDeclined with the reason InstrumentUnavailable: DEMO_X is unknown to the simulated broker.
docker compose exec app php artisan demo-analytics:publish-trade-signal --symbol=DEMO_X
# SignalRejected on referencePrice.currency: DEMO_A is quoted in EUR, not USD.
docker compose exec app php artisan demo-analytics:publish-trade-signal --symbol=DEMO_A --currency=USD
docker compose exec app php artisan demo-analytics:read-signal-outcomes
```

The command refuses a validity that ends before the trade signal is published. To see `SignalDeclined` with the reason `SignalExpired`, stop the queue worker, publish a trade signal whose validity ends a few seconds later, and start the worker after that time:

```sh
docker compose stop queue
docker compose exec app php artisan demo-analytics:publish-trade-signal --valid-until="$(docker compose exec -T app php -r "echo gmdate('Y-m-d\TH:i:s\Z', time() + 5);")"
sleep 10
docker compose start queue
docker compose exec app php artisan demo-analytics:read-signal-outcomes
```

## Operator panel

The operator logs in at http://localhost:8080/login with an e-mail address, a password, and a TOTP code. Only console commands manage the single operator account:

```sh
docker compose exec app php artisan trading:create-operator operator@example.test
docker compose exec app php artisan trading:enrol-operator-totp operator@example.test
docker compose exec app php artisan trading:reset-operator-password operator@example.test
```

The first and the last command ask for the password without echo. The enrolment command prints the TOTP secret and its `otpauth://` URI once; add either to an authenticator app. Running it again replaces the secret.

## Local order execution

This run takes a trade signal all the way to its signal outcome, locally and against the simulated broker only. The simulated broker holds no market prices: it fills an order at its limit price, and the scripted behavior of the instrument in its catalogue, in `src/Trading/Infrastructure/Resources/config.php`, decides whether the order fills. The same instrument always behaves the same way:

| Symbol | Behavior at the simulated broker | Ending |
| --- | --- | --- |
| `DEMO_A` | Accepted, then filled completely | `OrderFilled` |
| `DEMO_B` | Accepted; the step fills 12 units at its first run and 4 more at its second, and leaves at least one unit open | `OrderExpired` with the partial quantity when signal validity ends |
| `DEMO_C` | Accepted, never filled | `OrderExpired` with quantity zero when signal validity ends |
| `DEMO_D` | Rejected on submission | `OrderRejected` |
| `DEMO_E` | Accepted; the step fills 5 units at its first run, and the simulated broker cancels the rest on its own at its second | `OrderCancelled` with an executed quantity of 5 |
| `DEMO_F` | Accepted, but the response to the submission is lost; the step fills it completely only at its first run after a status query has found it | `OrderFilled` after a status query |

The steps below use `DEMO_A`.

1. Create the investment configuration of the [local trade signal flow](#local-trade-signal-flow) and the operator account of the [operator panel](#operator-panel).
2. Publish a trade signal for `DEMO_A`:

   ```sh
   docker compose exec app php artisan demo-analytics:publish-trade-signal --symbol=DEMO_A
   ```

3. Log in at http://localhost:8080/orders, where the order awaits approval, and approve it.
4. During a trading session of `DEMO`, the queue worker submits the order to the simulated broker. Outside one, the orders screen lists the order as approved and waiting for a trading session, and the scheduler submits it within a minute after the next session opens; [Trading sessions](#trading-sessions) shows how to move the session. The scheduler runs the simulated broker's step every 5 seconds; the step fills the order and reports the fill to Trade Maneuver. The orders screen then lists the order under terminal orders as filled, with complete execution progress.
5. Read the signal outcome, `OrderFilled` with the executed quantity:

   ```sh
   docker compose exec app php artisan demo-analytics:read-signal-outcomes
   ```

To see the other endings, publish the trade signal with `--symbol=DEMO_D` or `--symbol=DEMO_B` in step 2 and approve its order:

- For `DEMO_D`, the simulated broker rejects the order when the queue worker submits it. The orders screen lists the order under terminal orders as rejected, and `demo-analytics:read-signal-outcomes` shows `OrderRejected`, without an executed quantity.
- For `DEMO_B`, the next two runs of the step fill 12 units and then 4 more, but never the whole quantity. The orders screen lists the order under non-terminal orders as open, with partial execution progress and the executed quantity. The order stays open until its signal validity ends.

`TRADING_SIMULATED_BROKER_STEP_INTERVAL_SECONDS` sets the step's interval: 1, 2, 5, 10, 15, 20, 30, or 60 seconds. The simulated broker keeps its orders in its own PostgreSQL table, `simulated_broker_orders`, so they survive a restart.

### Uncertain submission

If a submission times out or its response is lost, Trade Maneuver cannot tell whether the broker received the order. The order stays submitting, and the orders screen shows when its submission started. Trade Maneuver never submits it again. Every 30 seconds the scheduler runs a step that asks the simulated broker for the status of each order that has been submitting for at least 2 minutes, by its client order identity, and records the answer. An order the broker holds becomes open, filled, or cancelled, and a rejected order ends as rejected. An order the broker does not know stays submitting until its signal validity ends and then lapses with `SignalExpired`. While the broker does not answer, the order never lapses. After each failed query the step waits twice as long before it asks again, up to 15 minutes.

To see this ending, publish a trade signal for `DEMO_F` and approve its order during a trading session of `DEMO`:

```sh
docker compose exec app php artisan demo-analytics:publish-trade-signal --symbol=DEMO_F
```

The queue worker's submission fails, and the orders screen lists the order as submitting. About two minutes later the status query finds the order open. The next run of the simulated broker's step fills it, and `demo-analytics:read-signal-outcomes` shows `OrderFilled` with the executed quantity. The simulated broker holds one order for its client order identity, because the order is never submitted again.

`TRADING_SUBMISSION_RESOLUTION_INTERVAL_SECONDS` sets the step's interval, with the same choices as the simulated broker's step. `TRADING_SUBMISSION_RESOLUTION_GRACE_PERIOD_SECONDS` sets how long an order is submitting before its first status query, and `TRADING_SUBMISSION_RESOLUTION_MAX_BACKOFF_SECONDS` the longest wait between two queries.

### End of signal validity

Every minute the scheduler raises the time event "signal validity ends" for orders whose trade signal validity has ended. An order still awaiting approval, or approved and waiting for a trading session, lapses, and its trade signal ends with `SignalDeclined` and the reason `SignalExpired`. An open order becomes cancelling, and Trade Maneuver asks the simulated broker to cancel the rest of it. The next run of the step confirms the cancellation, and the order expires with `OrderExpired` and the executed quantity, which may be zero. If the cancellation request fails, the order stays cancelling, and the next run of the time event sends the request again.

To see these endings, publish trade signals whose validity ends five minutes later. Set the time in a variable first:

```sh
VALID_UNTIL="$(docker compose exec -T app php -r "echo gmdate('Y-m-d\TH:i:s\Z', time() + 300);")"
docker compose exec app php artisan demo-analytics:publish-trade-signal --symbol=DEMO_A --valid-until="$VALID_UNTIL"
docker compose exec app php artisan demo-analytics:publish-trade-signal --symbol=DEMO_B --valid-until="$VALID_UNTIL"
docker compose exec app php artisan demo-analytics:publish-trade-signal --symbol=DEMO_C --valid-until="$VALID_UNTIL"
```

During a trading session of `DEMO`, approve the `DEMO_B` and `DEMO_C` orders as soon as they await approval, and leave the `DEMO_A` order undecided. Within a minute after the validity ends, the orders screen lists the `DEMO_A` order as lapsed. The `DEMO_B` and `DEMO_C` orders are cancelling for a moment and then expired, with an executed quantity of 16 and 0. If the `DEMO_A` order's approve or refuse form is open when the order lapses, the next update closes the form and says that the decision was not applied. Read the signal outcomes:

```sh
docker compose exec app php artisan demo-analytics:read-signal-outcomes
```

### Order cancellation

The operator can cancel an approved or an open order on the orders screen. The Cancel button of its row asks for confirmation first. An approved order has not reached the simulated broker, so it ends as cancelled at once with an executed quantity of zero. An open order becomes cancelling with the reason "operator", and the queue worker asks the simulated broker to cancel the rest of it. The next run of the step confirms the cancellation, and the order ends as cancelled with the units already executed, which stay executed. If the broker reports the entire quantity executed before it confirms, the order ends as filled. A failed cancellation request leaves the order cancelling, and the next run of the time event "signal validity ends" sends the request again. An order the operator cancelled ends with `OrderCancelled` even if its signal validity ends before the broker confirms.

To cancel an open order, publish a trade signal for `DEMO_C` and approve its order during a trading session of `DEMO`:

```sh
docker compose exec app php artisan demo-analytics:publish-trade-signal --symbol=DEMO_C
```

Once the orders screen lists the order as open, choose Cancel and then Cancel order. A few seconds later the order is cancelled with an executed quantity of 0, and `demo-analytics:read-signal-outcomes` shows `OrderCancelled`.

The simulated broker can also cancel an order on its own, outside Trade Maneuver. Publish a trade signal for `DEMO_E` and approve its order during a trading session:

```sh
docker compose exec app php artisan demo-analytics:publish-trade-signal --symbol=DEMO_E
```

The first run of the step after the submission fills 5 units, and the second cancels the rest. The orders screen lists the order as cancelled with an executed quantity of 5, and `demo-analytics:read-signal-outcomes` shows `OrderCancelled` with that quantity.

### Trading sessions

Trade Maneuver submits an approved order only during a regular trading session of its instrument's exchange. The fictional exchange `DEMO` has a session from Monday to Friday, from 09:00 up to but not including 17:30 in `Europe/Warsaw`, with no closed dates. `TRADING_SESSION_CALENDAR=static` in `.env` selects the calendar that reads these hours from `src/Trading/Infrastructure/Resources/config.php`. Without that line the application stops with an error when it needs the calendar, so add it to a `.env` created before the calendar existed.

These variables in `.env` override the hours of `DEMO`:

| Variable | Value | Default |
| --- | --- | --- |
| `TRADING_SESSION_DEMO_TRADING_DAYS` | ISO-8601 day numbers separated by commas, 1 for Monday to 7 for Sunday; empty for no session at all | `1,2,3,4,5` |
| `TRADING_SESSION_DEMO_OPENS_AT` | Opening time, `HH:MM` | `09:00` |
| `TRADING_SESSION_DEMO_CLOSES_AT` | Closing time, `HH:MM`, later than the opening time | `17:30` |
| `TRADING_SESSION_DEMO_TIME_ZONE` | Time zone of the two times | `Europe/Warsaw` |
| `TRADING_SESSION_DEMO_CLOSED_DATES` | Dates without a session, `YYYY-MM-DD`, separated by commas | none |

To see both an immediate submission and an order waiting for the next session in one local run:

1. Set `TRADING_SESSION_DEMO_TRADING_DAYS=1,2,3,4,5,6,7`, so that today is a trading day, and set `TRADING_SESSION_DEMO_OPENS_AT` to a time about five minutes from now in `Europe/Warsaw`. After 17:25, also set `TRADING_SESSION_DEMO_CLOSES_AT` to a later time, such as `23:59`, because the opening has to come before the closing.
2. Run `docker compose restart queue scheduler`, so the worker and the scheduler read the new values.
3. Publish a trade signal for `DEMO_A` and approve its order as in the steps above. The orders screen lists the order as approved, with the note "Waiting for a trading session", and the order is not submitted.
4. Within a minute after the opening time, the scheduler submits the order, and the simulated broker fills it.
5. Approve another `DEMO_A` order while the session is open. The queue worker submits it at once.

Remove the variables and restart the two services again to go back to the default hours.

## Quality checks

Before opening a pull request, run `git fetch` so that `origin/main` is current, then `CI_WITH_MUTATION=diff make ci` for the pull-request checks. Run `make scan-images` as well, because CI runs the image scan in its own job outside `make ci`, and run `make e2e` when the pull request changes the GUI. `make ci` alone runs the complete pipeline, including the full Infection run. For CI configuration changes, follow the [three-step verification process](SDLC.md#changes-to-ci-configuration). [The development reference](docs/development.md#ci-quality-checks) lists the checks, their configuration, the Infection variants, and the reports.

## Backlog and contributions

Follow the [SDLC contract](SDLC.md) for task preparation, approval, review, and delivery. It distinguishes the current CI pipeline from planned automation and CD.

The task backlog is in `docs/tasks/`. A task with `status: approved` on `main` holds the requirements for its implementation, and a task with `status: done` records what was delivered.

This project has no [license](#license) and accepts no contributions from anyone other than its author. It does not use GitHub Issues, and pull requests from other people will not be merged.

## License

No license has been selected for this project's original code yet, so all rights are reserved. Apart from what the GitHub Terms of Service allow for public repositories, no permission to use, copy, modify, or distribute that code is granted.

## Third-party licenses

Third-party components keep their own licenses. [THIRD_PARTY_NOTICES.md](THIRD_PARTY_NOTICES.md) holds Laravel's MIT notice and says where to find the licenses of the dependencies.
