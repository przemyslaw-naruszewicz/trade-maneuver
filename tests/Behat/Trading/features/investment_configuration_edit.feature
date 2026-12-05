Feature: Investment configuration editing
  The operator edits the order amount, the limit price tolerance, and the authorized analytics applications of the
  investment configuration. An edit applies only to trade signals evaluated afterwards: existing orders keep their
  settings snapshot, and later trade signals from a removed analytics application end with SignalRejected.

  Background:
    Given the analytics application "demo-analytics" publishes as the RabbitMQ user "demo-analytics"
    And the time is "2026-11-09T10:00:00Z"
    And the broker lists the instrument "DEMO_A" as available, quoted in "EUR"
    And the investment configuration "demo-investment" with the order amount "1000.00" EUR and the limit price tolerance "2.00" % authorizes the analytics application "demo-analytics"
    And "demo-analytics" delivers the trade signal "purchase" with "referencePrice.amount" set to "10.00"
    And Trade Maneuver evaluates the trade signal "purchase"
    And the time is "2026-11-09T11:00:00Z"

  Scenario: New order settings apply to later trade signals while an existing order keeps its snapshot
    Given the order of the trade signal "purchase" still awaits approval with the limit price "10.20" EUR and the quantity 98
    When the operator edits the investment configuration to the order amount "2000.00" EUR and the limit price tolerance "1.00" %
    And "demo-analytics" delivers the trade signal "repurchase" with "referencePrice.amount" set to "10.00"
    And Trade Maneuver evaluates the trade signal "repurchase"
    Then the order of the trade signal "purchase" still awaits approval with the limit price "10.20" EUR and the quantity 98
    And the trade signal "repurchase" leads to one order awaiting approval with the limit price "10.10" EUR and the quantity 198

  Scenario: A later trade signal from a removed analytics application is rejected
    Given the analytics application "demo-analytics-2" publishes as the RabbitMQ user "demo-analytics-2"
    When the operator edits the investment configuration to authorize only the analytics application "demo-analytics-2"
    And "demo-analytics" delivers the trade signal "repurchase"
    Then the trade signal "repurchase" ends with one SignalRejected outcome listing a violation of "source"
    And the order of the trade signal "purchase" still awaits approval with the limit price "10.20" EUR and the quantity 98
