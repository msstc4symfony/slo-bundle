<?php

declare(strict_types=1);

namespace Msstc4Symfony\SloBundle\Infrastructure\Console;

use Msstc4Symfony\SloBundle\Application\ScheduledTask\ScheduledTaskRun;
use Symfony\Component\Console\Command\Command;

/**
 * @internal
 */
final readonly class ConsoleCommandFrame
{
    public function __construct(
        public ?Command $command,
        public ?ScheduledTaskRun $run,
    ) {
    }
}
