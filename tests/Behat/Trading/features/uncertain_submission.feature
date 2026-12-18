Feature: Resolution of an uncertain submission
  When the outcome of a submission is uncertain, as after a timeout or a lost response, the order stays submitting and
  is never submitted again. Once the grace period has passed, a scheduled step asks the broker for the order's status by
  its client order identity and records the answer, so an order the broker holds becomes open and fills as usual.

  Background:
    Given the analytics application "demo-analytics" publishes as the RabbitMQ user "demo-analytics"
    And the time is "2026-11-09T10:00:00Z"
    And the broker lists the instrument "DEMO_A" as available, quoted in "EUR"
    And the broker fills every order for the instrument "DEMO_A" completely
    And the investment configuration "demo-investment" with the order amount "200.00" EUR and the limit price tolerance "2.00" % authorizes the analytics application "demo-analytics"
    And "demo-analytics" delivers the trade signal "purchase" with "referencePrice.amount" set to "10.00"
    And Trade Maneuver evaluates the trade signal "purchase"
    And the time is "2026-11-09T11:00:00Z"

  Scenario: A submission timeout is resolved by a status query that finds the order open, and the order then fills and ends with OrderFilled
    Given the broker accepts the next order but its response to the submission is lost
    When the operator approves the order of the trade signal "purchase" with the new limit price "10.38" EUR
    And Trade Maneuver submits the order of the trade signal "purchase"
    Then the order of the trade signal "purchase" is submitting
    When the time is "2026-11-09T11:02:00Z"
    And the scheduled step "uncertain submissions are resolved" runs
    Then the broker received one status query for the order of the trade signal "purchase"
    And the order of the trade signal "purchase" is open at the broker with no execution progress
    When the broker reports the fills of its orders
    And Trade Maneuver records the signal outcome of the trade signal "purchase"
    Then the broker received one limit buy order for 19 units of "DEMO_A" at the limit price "10.38" EUR
    And the order of the trade signal "purchase" is filled with the executed quantity 19 of 19 at "2026-11-09T11:02:00Z"
    And the trade signal "purchase" ends with one OrderFilled outcome with the executed quantity 19
