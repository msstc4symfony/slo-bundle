<?php

declare(strict_types=1);

namespace Msstc4Symfony\SloBundle\Application\ScheduledTask;

use Msstc4Symfony\SloBundle\Application\Evaluation\RecordEvent\Input;
use Msstc4Symfony\SloBundle\Application\Port\EventRecorderInterface;
use Msstc4Symfony\SloBundle\Application\Port\MonotonicClockInterface;
use Msstc4Symfony\SloBundle\Application\Port\ScheduledTaskRunOutcome;
use Msstc4Symfony\SloBundle\Application\Port\ScheduledTaskRunWriterInterface;
use Msstc4Symfony\SloBundle\Domain\Enum\Outcome;
use Msstc4Symfony\SloBundle\Domain\Enum\PointType;
use Msstc4Symfony\SloBundle\Domain\Repository\SloCatalogInterface;
use Msstc4Symfony\SloBundle\Domain\ValueObject\Observation;
use Msstc4Symfony\SloBundle\Domain\ValueObject\PointId;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Times a scheduled-task run with its own clock, writes run metrics and passes the final outcome to the recorder.
 * Knows nothing of Messenger, so any trigger of a task can drive it. Fail-open: nothing leaves it.
 *
 * @internal
 */
final readonly class ScheduledTaskRunTracker
{
    public const NOT_RECORDED = 'Scheduled task run was not recorded.';

    public function __construct(
        private SloCatalogInterface $catalog,
        private EventRecorderInterface $recorder,
        private ScheduledTaskRunWriterInterface $runs,
        private MonotonicClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    public function isMonitored(PointId $point): bool
    {
        try {
            return $this->catalog->forPoint($point) !== [] || $this->catalog->conflictedNamesFor($point) !== [];
        } catch (Throwable $e) {
            $this->warn($point, $e);

            return false;
        }
    }

    /**
     * A failing `started` write still leaves the run to be finished.
     */
    public function begin(PointId $point): ?ScheduledTaskRun
    {
        if (!$this->isMonitored($point)) {
            return null;
        }
        try {
            $run = new ScheduledTaskRun($point, $this->clock->now());
        } catch (Throwable $e) {
            $this->warn($point, $e);

            return null;
        }
        try {
            $this->runs->started($point);
        } catch (Throwable $e) {
            $this->warn($point, $e);
        }

        return $run;
    }

    /**
     * A failing clock still finishes the run (duration 0.0), so a bundle fault is not counted as an unfinished run,
     * but writes no SLO event, whose latency would be wrong.
     */
    public function end(ScheduledTaskRun $run, ScheduledTaskRunOutcome $outcome): void
    {
        $point = $run->point;
        $duration = null;
        try {
            $duration = ($this->clock->now() - $run->startedAt) / 1e9;
        } catch (Throwable $e) {
            $this->warn($point, $e);
        }
        $sloOutcome = $this->sloOutcome($outcome);
        if ($duration !== null && $sloOutcome instanceof Outcome) {
            try {
                $this->recorder->record(new Input($point, Observation::outcome(PointType::ScheduledTask, $sloOutcome, $duration)));
            } catch (Throwable $e) {
                $this->warn($point, $e);
            }
        }
        try {
            $this->runs->finished($point, $outcome, $duration ?? 0.0);
        } catch (Throwable $e) {
            $this->warn($point, $e);
        }
    }

    /**
     * A retried attempt is not a final outcome: no SLO event.
     */
    private function sloOutcome(ScheduledTaskRunOutcome $outcome): ?Outcome
    {
        return match ($outcome) {
            ScheduledTaskRunOutcome::Success => Outcome::Success,
            ScheduledTaskRunOutcome::ExpectedFailure => Outcome::ExpectedFailure,
            ScheduledTaskRunOutcome::Error => Outcome::Error,
            ScheduledTaskRunOutcome::Retried => null,
        };
    }

    private function warn(PointId $point, Throwable $e): void
    {
        $this->logger->warning(self::NOT_RECORDED, ['task' => $point->id, 'exception' => $e]);
    }
}
