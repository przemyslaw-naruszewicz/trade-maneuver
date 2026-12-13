Feature: Submission during a trading session
  An approved order is submitted to the broker only during a regular trading session of its instrument's exchange. An
  order approved outside a session stays approved and waits; the scheduled time event "a trading session opens" submits
  it once the next session opens.

  Background:
    Given the analytics application "demo-analytics" publishes as the RabbitMQ user "demo-analytics"
    And the time is "2026-11-09T10:00:00Z"
    And the broker lists the instrument "DEMO_A" as available, quoted in "EUR"
    And the investment configuration "demo-investment" with the order amount "200.00" EUR and the limit price tolerance "2.00" % authorizes the analytics application "demo-analytics"
    And "demo-analytics" delivers the trade signal "purchase" with "referencePrice.amount" set to "10.00"
    And Trade Maneuver evaluates the trade signal "purchase"
    And the only trading session of the exchange "DEMO" opens at "2026-11-09T12:00:00Z" and closes at "2026-11-09T16:30:00Z"

  Scenario: An order approved during an open trading session is submitted at once
    Given the time is "2026-11-09T13:00:00Z"
    When the operator approves the order of the trade signal "purchase" with the new limit price "10.38" EUR
    And Trade Maneuver submits the order of the trade signal "purchase"
    Then the broker received one limit buy order for 19 units of "DEMO_A" at the limit price "10.38" EUR
    And the order of the trade signal "purchase" is open at the broker with no execution progress

  Scenario: An order approved outside a trading session waits for the next session and is submitted when it opens
    Given the time is "2026-11-09T11:00:00Z"
    When the operator approves the order of the trade signal "purchase" with the new limit price "10.38" EUR
    And Trade Maneuver submits the order of the trade signal "purchase"
    Then the broker received no order
    And the order of the trade signal "purchase" is approved with the limit price "10.38" EUR and the quantity 19
    When the time is "2026-11-09T11:59:00Z"
    And the scheduled time event "a trading session opens" runs
    Then the broker received no order
    When the time is "2026-11-09T12:00:00Z"
    And the scheduled time event "a trading session opens" runs
    Then the broker received one limit buy order for 19 units of "DEMO_A" at the limit price "10.38" EUR
    And the order of the trade signal "purchase" is open at the broker with no execution progress
