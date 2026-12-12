Feature: Order submission and execution
  An approved order is submitted to the simulated broker right after its approval, as a limit buy order. The broker
  accepts it, and an order whose entire quantity the broker executes ends as filled. Its trade signal then ends with the
  signal outcome OrderFilled and the executed quantity.

  Background:
    Given the analytics application "demo-analytics" publishes as the RabbitMQ user "demo-analytics"
    And the time is "2026-11-09T10:00:00Z"
    And the broker lists the instrument "DEMO_A" as available, quoted in "EUR"
    And the broker fills every order for the instrument "DEMO_A" completely
    And the investment configuration "demo-investment" with the order amount "200.00" EUR and the limit price tolerance "2.00" % authorizes the analytics application "demo-analytics"
    And "demo-analytics" delivers the trade signal "purchase" with "referencePrice.amount" set to "10.00"
    And Trade Maneuver evaluates the trade signal "purchase"
    And the time is "2026-11-09T11:00:00Z"

  Scenario: An approved order is submitted, filled completely, and ends with OrderFilled and the full executed quantity
    When the operator approves the order of the trade signal "purchase" with the new limit price "10.38" EUR
    And Trade Maneuver submits the order of the trade signal "purchase"
    And the broker reports the fills of its orders
    And Trade Maneuver records the signal outcome of the trade signal "purchase"
    Then the broker received one limit buy order for 19 units of "DEMO_A" at the limit price "10.38" EUR
    And the order of the trade signal "purchase" is filled with the executed quantity 19 of 19
    And the trade signal "purchase" ends with one OrderFilled outcome with the executed quantity 19
