Feature: Order cancellation
  The operator can cancel an approved order, which never reaches the broker, or an open order, which Trade Maneuver
  asks the broker to cancel. The broker may also cancel an open order on its own, outside Trade Maneuver. Each ends with
  OrderCancelled and the executed quantity.

  Background:
    Given the analytics application "demo-analytics" publishes as the RabbitMQ user "demo-analytics"
    And the time is "2026-11-09T10:00:00Z"
    And the investment configuration "demo-investment" with the order amount "200.00" EUR and the limit price tolerance "2.00" % authorizes the analytics application "demo-analytics"

  Scenario: The operator cancels an approved order, which ends with OrderCancelled and quantity zero
    Given the broker lists the instrument "DEMO_A" as available, quoted in "EUR"
    And "demo-analytics" delivers the trade signal "purchase" with "referencePrice.amount" set to "10.90"
    And Trade Maneuver evaluates the trade signal "purchase"
    And the time is "2026-11-09T11:00:00Z"
    And the operator approves the order of the trade signal "purchase" with the new limit price "11.00" EUR
    When the operator cancels the order of the trade signal "purchase"
    And Trade Maneuver submits the order of the trade signal "purchase"
    And Trade Maneuver records the signal outcome of the trade signal "purchase"
    Then the order of the trade signal "purchase" is cancelled by the operator with the executed quantity 0 of 18
    And the cancellation of the order of the trade signal "purchase" is audited as the operator's "cancelled"
    And the trade signal "purchase" ends with one OrderCancelled outcome with the executed quantity 0
    And the broker received no order
    And the broker received no cancellation request

  Scenario: The operator cancels an open order with a partial fill, which ends with OrderCancelled and the partial executed quantity
    Given the broker lists the instrument "DEMO_E" as available, quoted in "EUR"
    And the broker fills every order for the instrument "DEMO_E" in parts of 5 and 9 units
    And "demo-analytics" delivers the trade signal "purchase" with "instrument.symbol" set to "DEMO_E" and "referencePrice.amount" set to "14.00"
    And Trade Maneuver evaluates the trade signal "purchase"
    And the time is "2026-11-09T11:00:00Z"
    And the operator approves the order of the trade signal "purchase" with the new limit price "14.05" EUR
    And Trade Maneuver submits the order of the trade signal "purchase"
    And the broker reports the fills of its orders
    When the operator cancels the order of the trade signal "purchase"
    Then the order of the trade signal "purchase" is cancelling for the operator with the executed quantity 5 of 14
    And the cancellation of the order of the trade signal "purchase" is audited as the operator's "cancellation_started"
    When Trade Maneuver requests the cancellation of the order of the trade signal "purchase"
    Then the broker received a request to cancel the order of the trade signal "purchase"
    When the broker confirms the cancellations of its orders
    And Trade Maneuver records the signal outcome of the trade signal "purchase"
    Then the order of the trade signal "purchase" is cancelled by the operator with the executed quantity 5 of 14
    And the trade signal "purchase" ends with one OrderCancelled outcome with the executed quantity 5

  Scenario: The broker cancels an open order on its own, which ends with OrderCancelled and the executed quantity
    Given the broker lists the instrument "DEMO_E" as available, quoted in "EUR"
    And the broker fills every order for the instrument "DEMO_E" by 5 units and then cancels the remainder on its own
    And "demo-analytics" delivers the trade signal "purchase" with "instrument.symbol" set to "DEMO_E" and "referencePrice.amount" set to "14.00"
    And Trade Maneuver evaluates the trade signal "purchase"
    And the time is "2026-11-09T11:00:00Z"
    And the operator approves the order of the trade signal "purchase" with the new limit price "14.05" EUR
    And Trade Maneuver submits the order of the trade signal "purchase"
    And the broker reports the fills of its orders
    When the broker reports the cancellations it made on its own
    And Trade Maneuver records the signal outcome of the trade signal "purchase"
    Then the order of the trade signal "purchase" is cancelled by the broker with the executed quantity 5 of 14
    And the trade signal "purchase" ends with one OrderCancelled outcome with the executed quantity 5
    And the broker received no cancellation request
