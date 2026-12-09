<?php

declare(strict_types=1);

namespace Msstc4Symfony\SloBundle\Test\Fixtures\MessageTask\Invalid;

use Msstc4Symfony\SloBundle\Application\Attribute\ScheduledTask;

#[ScheduledTask]
abstract class AbstractMarked
{
}
