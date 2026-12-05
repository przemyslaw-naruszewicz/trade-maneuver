<?php

declare(strict_types=1);

namespace Tests\PHPStan;

use PHPStan\Rules\Rule;
use Spaze\PHPStan\Rules\Disallowed\Calls\StaticCalls;

/**
 * @extends AggregateStateRuleTestCase<StaticCalls>
 */
final class AggregateFromStoredStateCallTest extends AggregateStateRuleTestCase
{
    private const string FROM_STORED_STATE_MESSAGE = 'Calling TradeManeuver\Fixture\Domain\Widget\Widget::fromStoredState() is forbidden, only a repository rebuilds an aggregate from its stored state (ADR-0002). [TradeManeuver\Fixture\Domain\Widget\Widget::fromStoredState() matches TradeManeuver\*\Domain\*::fromStoredState()]';

    protected function getRule(): Rule
    {
        return self::getContainer()->getByType(StaticCalls::class);
    }

    public function test_only_calls_outside_a_repository_implementation_or_a_test_are_reported(): void
    {
        $this->analyse($this->fixtures(), [
            [self::FROM_STORED_STATE_MESSAGE, 31],
        ]);
    }
}
