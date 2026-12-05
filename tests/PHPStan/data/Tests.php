<?php

declare(strict_types=1);

namespace Tests\Fixture\Widget;

use PHPUnit\Framework\TestCase;
use TradeManeuver\Fixture\Domain\Widget\Widget;

final class WidgetTest extends TestCase
{
    public function test_state(Widget $widget): void
    {
        $widget->state();
    }

    public function test_from_stored_state(): void
    {
        Widget::fromStoredState();
    }
}
