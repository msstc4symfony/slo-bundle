<?php

declare(strict_types=1);

namespace Msstc4Symfony\SloBundle\Test\Fixtures\MessageTask;

use Msstc4Symfony\SloBundle\Application\Attribute\ScheduledTask;

#[ScheduledTask]
final readonly class IgnoredTaskMessage
{
}
