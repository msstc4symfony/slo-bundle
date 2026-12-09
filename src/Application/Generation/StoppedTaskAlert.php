<?php

declare(strict_types=1);

namespace Msstc4Symfony\SloBundle\Application\Generation;

use Msstc4Symfony\SloBundle\Domain\ValueObject\PointId;
use Msstc4Symfony\SloBundle\Domain\ValueObject\SloName;
use Msstc4Symfony\SloBundle\Domain\ValueObject\StoppedAfter;

/**
 * One scheduled task of an SLO that gets a SloScheduledTaskNotRunning alert.
 *
 * @internal
 */
final readonly class StoppedTaskAlert
{
    public function __construct(
        public SloName $slo,
        public PointId $task,
        public StoppedAfter $after,
    ) {
    }
}
