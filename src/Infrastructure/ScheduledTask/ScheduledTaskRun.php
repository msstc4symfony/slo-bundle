<?php

declare(strict_types=1);

namespace Msstc4Symfony\SloBundle\Infrastructure\ScheduledTask;

use Msstc4Symfony\SloBundle\Domain\ValueObject\PointId;

/**
 * @internal
 */
final readonly class ScheduledTaskRun
{
    /**
     * @param int $startedAt MonotonicClockInterface::now() at the start, in nanoseconds
     */
    public function __construct(
        public PointId $point,
        public int $startedAt,
    ) {
    }
}
