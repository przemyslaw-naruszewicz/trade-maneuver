Feature: End of signal validity
  When a trade signal's validity ends, its order may no longer lead to trading. An order not yet submitted lapses, and
  the trade signal is declined with the reason SignalExpired. An open order is cancelling until the broker confirms the
  cancellation of its remainder; it then ends as expired with the executed quantity, or as filled when the broker
  reports its entire quantity executed while it is cancelling.

  Background:
    Given the analytics application "demo-analytics" publishes as the RabbitMQ user "demo-analytics"
    And the time is "2026-11-09T10:00:00Z"
    And the investment configuration "demo-investment" with the order amount "200.00" EUR and the limit price tolerance "2.00" % authorizes the analytics application "demo-analytics"

  Scenario: An order awaiting approval lapses at the end of signal validity and its trade signal is declined
    Given the broker lists the instrument "DEMO_A" as available, quoted in "EUR"
    And "demo-analytics" delivers the trade signal "purchase" with "referencePrice.amount" set to "10.00"
    And Trade Maneuver evaluates the trade signal "purchase"
    When the time is "2026-11-10T16:00:00Z"
    And the scheduled time event "signal validity ends" runs
    And Trade Maneuver records the signal outcome of the trade signal "purchase"
    Then the order of the trade signal "purchase" is lapsed
    And the trade signal "purchase" ends with one SignalDeclined outcome with the reason "SignalExpired"
    And the broker received no order

  Scenario: An approved order waiting for a trading session lapses when signal validity ends before the session opens
    Given the broker lists the instrument "DEMO_A" as available, quoted in "EUR"
    And "demo-analytics" delivers the trade signal "purchase" with "referencePrice.amount" set to "10.00"
    And Trade Maneuver evaluates the trade signal "purchase"
    And the only trading session of the exchange "DEMO" opens at "2026-11-10T17:00:00Z" and closes at "2026-11-10T21:00:00Z"
    And the time is "2026-11-09T11:00:00Z"
    And the operator approves the order of the trade signal "purchase" with the new limit price "10.38" EUR
    And Trade Maneuver submits the order of the trade signal "purchase"
    And the order of the trade signal "purchase" stays approved
    When the time is "2026-11-10T16:00:00Z"
    And the scheduled time event "signal validity ends" runs
    And Trade Maneuver records the signal outcome of the trade signal "purchase"
    And the time is "2026-11-10T17:00:00Z"
    And the scheduled time event "a trading session opens" runs
    Then the order of the trade signal "purchase" is lapsed
    And the trade signal "purchase" ends with one SignalDeclined outcome with the reason "SignalExpired"
    And the broker received no order

  Scenario: An open order with a partial fill expires with OrderExpired and the partial executed quantity
    Given the broker lists the instrument "DEMO_B" as available, quoted in "EUR"
    And the broker fills every order for the instrument "DEMO_B" in parts of 12 and 4 units
    And "demo-analytics" delivers the trade signal "purchase" with "instrument.symbol" set to "DEMO_B" and "referencePrice.amount" set to "6.50"
    And Trade Maneuver evaluates the trade signal "purchase"
    And the time is "2026-11-09T11:00:00Z"
    And the operator approves the order of the trade signal "purchase" with the new limit price "6.60" EUR
    And Trade Maneuver submits the order of the trade signal "purchase"
    And the broker reports the fills of its orders
    And the broker reports the fills of its orders
    When the time is "2026-11-10T16:00:00Z"
    And the scheduled time event "signal validity ends" runs
    Then the order of the trade signal "purchase" is cancelling with the executed quantity 16 of 30
    And the broker received a request to cancel the order of the trade signal "purchase"
    When the broker confirms the cancellations of its orders
    And Trade Maneuver records the signal outcome of the trade signal "purchase"
    Then the order of the trade signal "purchase" is expired with the executed quantity 16 of 30
    And the trade signal "purchase" ends with one OrderExpired outcome with the executed quantity 16

  Scenario: An open order with no fill expires with OrderExpired and quantity zero
    Given the broker lists the instrument "DEMO_C" as available, quoted in "EUR"
    And "demo-analytics" delivers the trade signal "purchase" with "instrument.symbol" set to "DEMO_C" and "referencePrice.amount" set to "27.00"
    And Trade Maneuver evaluates the trade signal "purchase"
    And the time is "2026-11-09T11:00:00Z"
    And the operator approves the order of the trade signal "purchase" with the new limit price "27.40" EUR
    And Trade Maneuver submits the order of the trade signal "purchase"
    And the broker reports the fills of its orders
    When the time is "2026-11-10T16:00:00Z"
    And the scheduled time event "signal validity ends" runs
    Then the order of the trade signal "purchase" is cancelling with the executed quantity 0 of 7
    And the broker received a request to cancel the order of the trade signal "purchase"
    When the broker confirms the cancellations of its orders
    And Trade Maneuver records the signal outcome of the trade signal "purchase"
    Then the order of the trade signal "purchase" is expired with the executed quantity 0 of 7
    And the trade signal "purchase" ends with one OrderExpired outcome with the executed quantity 0

  Scenario: An order fully filled while cancelling ends with OrderFilled
    Given the broker lists the instrument "DEMO_B" as available, quoted in "EUR"
    And the broker fills every order for the instrument "DEMO_B" in parts of 16 and 14 units
    And "demo-analytics" delivers the trade signal "purchase" with "instrument.symbol" set to "DEMO_B" and "referencePrice.amount" set to "6.50"
    And Trade Maneuver evaluates the trade signal "purchase"
    And the time is "2026-11-09T11:00:00Z"
    And the operator approves the order of the trade signal "purchase" with the new limit price "6.60" EUR
    And Trade Maneuver submits the order of the trade signal "purchase"
    And the broker reports the fills of its orders
    When the time is "2026-11-10T16:00:00Z"
    And the scheduled time event "signal validity ends" runs
    Then the order of the trade signal "purchase" is cancelling with the executed quantity 16 of 30
    When the broker reports the fills of its orders
    And the broker confirms the cancellations of its orders
    And Trade Maneuver records the signal outcome of the trade signal "purchase"
    Then the order of the trade signal "purchase" is filled while cancelling with the executed quantity 30 of 30
    And the trade signal "purchase" ends with one OrderFilled outcome with the executed quantity 30
