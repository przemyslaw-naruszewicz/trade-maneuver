Feature: Broker rejection and partial fills
  The simulated broker may refuse to accept a submitted order, which ends the order as rejected, and its trade signal
  with the signal outcome OrderRejected. The broker may also execute an order in parts: each fill raises the executed
  quantity, and the order stays open with partial execution progress until its entire quantity is executed.

  Background:
    Given the analytics application "demo-analytics" publishes as the RabbitMQ user "demo-analytics"
    And the time is "2026-11-09T10:00:00Z"
    And the investment configuration "demo-investment" with the order amount "200.00" EUR and the limit price tolerance "2.00" % authorizes the analytics application "demo-analytics"

  Scenario: An order filled partly and then completely ends with OrderFilled and the full executed quantity
    Given the broker lists the instrument "DEMO_B" as available, quoted in "EUR"
    And the broker fills every order for the instrument "DEMO_B" in parts of 12 and 16 units
    And "demo-analytics" delivers the trade signal "purchase" with "instrument.symbol" set to "DEMO_B" and "referencePrice.amount" set to "7.00"
    And Trade Maneuver evaluates the trade signal "purchase"
    And the time is "2026-11-09T11:00:00Z"
    And the operator approves the order of the trade signal "purchase" with the new limit price "7.12" EUR
    And Trade Maneuver submits the order of the trade signal "purchase"
    When the broker reports the fills of its orders
    Then the order of the trade signal "purchase" is open with partial execution progress and the executed quantity 12 of 28
    And no signal outcome is recorded
    When the broker reports the fills of its orders
    And Trade Maneuver records the signal outcome of the trade signal "purchase"
    Then the order of the trade signal "purchase" is filled with the executed quantity 28 of 28
    And the trade signal "purchase" ends with one OrderFilled outcome with the executed quantity 28

  Scenario: A broker rejection ends with OrderRejected
    Given the broker lists the instrument "DEMO_D" as available, quoted in "EUR"
    And the broker rejects every order for the instrument "DEMO_D"
    And "demo-analytics" delivers the trade signal "purchase" with "instrument.symbol" set to "DEMO_D" and "referencePrice.amount" set to "21.00"
    And Trade Maneuver evaluates the trade signal "purchase"
    And the time is "2026-11-09T11:00:00Z"
    And the operator approves the order of the trade signal "purchase" with the new limit price "21.30" EUR
    When Trade Maneuver submits the order of the trade signal "purchase"
    And Trade Maneuver records the signal outcome of the trade signal "purchase"
    Then the broker received one limit buy order for 9 units of "DEMO_D" at the limit price "21.30" EUR
    And the order of the trade signal "purchase" is rejected
    And the trade signal "purchase" ends with one OrderRejected outcome
