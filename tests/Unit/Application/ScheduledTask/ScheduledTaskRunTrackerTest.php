<?php

declare(strict_types=1);

namespace Msstc4Symfony\SloBundle\Test\Unit\Application\ScheduledTask;

use Msstc4Symfony\SloBundle\Application\Attribute\Availability;
use Msstc4Symfony\SloBundle\Application\Attribute\Slo;
use Msstc4Symfony\SloBundle\Application\Discovery\CatalogAssembler;
use Msstc4Symfony\SloBundle\Application\Discovery\ScheduledTaskPoint;
use Msstc4Symfony\SloBundle\Application\Evaluation\RecordEvent\Input;
use Msstc4Symfony\SloBundle\Application\Port\EventRecorderInterface;
use Msstc4Symfony\SloBundle\Application\Port\ScheduledTaskRunOutcome;
use Msstc4Symfony\SloBundle\Application\ScheduledTask\ScheduledTaskRun;
use Msstc4Symfony\SloBundle\Application\ScheduledTask\ScheduledTaskRunTracker;
use Msstc4Symfony\SloBundle\Domain\Enum\Outcome;
use Msstc4Symfony\SloBundle\Domain\ValueObject\PointId;
use Msstc4Symfony\SloBundle\Infrastructure\Catalog\CompiledSloCatalog;
use Msstc4Symfony\SloBundle\Test\Unit\Application\Catalog\CatalogFixture;
use Msstc4Symfony\SloBundle\Test\Unit\Application\Operation\FakeClock;
use Msstc4Symfony\SloBundle\Test\Unit\Application\Operation\ThrowingCatalog;
use Msstc4Symfony\SloBundle\Test\Unit\Application\Operation\ThrowingClock;
use Msstc4Symfony\SloBundle\Test\Unit\Infrastructure\Scheduler\RecordingEventRecorder;
use Msstc4Symfony\SloBundle\Test\Unit\Infrastructure\Scheduler\RecordingRunWriter;
use Msstc4Symfony\SloBundle\Test\Unit\Infrastructure\Symfony\RecordingLogger;
use Override;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ScheduledTaskRunTrackerTest extends TestCase
{
    private const SECOND = 1_000_000_000;

    private const TASK = 'app.cleanup::__invoke';

    private CompiledSloCatalog $catalog;

    private RecordingEventRecorder $recorder;

    private FakeClock $clock;

    private RecordingLogger $logger;

    #[Override]
    protected function setUp(): void
    {
        $this->catalog = CatalogFixture::build(static function (CatalogAssembler $assembler): void {
            $assembler->declare(ScheduledTaskPoint::forService('app.cleanup', '__invoke'), new Slo('cleanup.run', [new Availability(99)], deadline: '2m'));
        });
        $this->recorder = new RecordingEventRecorder();
        $this->clock = new FakeClock(self::SECOND);
        $this->logger = new RecordingLogger();
    }

    public function testUnmonitoredPointIsNoRun(): void
    {
        $writer = new RecordingRunWriter();

        $run = $this->tracker($writer)->begin(ScheduledTaskPoint::forService('app.other', '__invoke'));

        self::assertNull($run);
        self::assertSame([], $writer->calls);
        self::assertSame([], $this->recorder->inputs);
    }

    public function testRunWritesStartedThenFinishedWithItsDuration(): void
    {
        $writer = new RecordingRunWriter();
        $tracker = $this->tracker($writer);

        $run = $tracker->begin($this->point());
        self::assertInstanceOf(ScheduledTaskRun::class, $run);
        self::assertSame(self::SECOND, $run->startedAt);
        $this->clock->nanoseconds = 3_500_000_000;
        $tracker->end($run, ScheduledTaskRunOutcome::Success);

        self::assertSame([['started', self::TASK], ['finished', self::TASK, ScheduledTaskRunOutcome::Success, 2.5]], $writer->calls);
        self::assertCount(1, $this->recorder->inputs);
        self::assertSame(Outcome::Success, $this->recorder->inputs[0]->observation->outcome);
        self::assertSame([], $this->logger->records);
    }

    public function testRetriedRunWritesNoSloEvent(): void
    {
        $writer = new RecordingRunWriter();
        $tracker = $this->tracker($writer);

        $run = $tracker->begin($this->point());
        self::assertInstanceOf(ScheduledTaskRun::class, $run);
        $tracker->end($run, ScheduledTaskRunOutcome::Retried);

        self::assertSame([], $this->recorder->inputs);
        self::assertSame(['finished', self::TASK, ScheduledTaskRunOutcome::Retried, 0.0], $writer->calls[1]);
    }

    public function testFailingStartedWriteStillReturnsTheRun(): void
    {
        $writer = new RecordingRunWriter(failOnStarted: true);

        $run = $this->tracker($writer)->begin($this->point());

        self::assertInstanceOf(ScheduledTaskRun::class, $run);
        self::assertSame([['warning', 'Scheduled task run was not recorded.']], $this->logger->records);
    }

    public function testFailingRecorderStillWritesFinished(): void
    {
        $writer = new RecordingRunWriter();
        $recorder = new class implements EventRecorderInterface {
            #[Override]
            public function record(Input $input): void
            {
                throw new RuntimeException('recorder down');
            }
        };
        $tracker = new ScheduledTaskRunTracker($this->catalog, $recorder, $writer, $this->clock, $this->logger);

        $run = $tracker->begin($this->point());
        self::assertInstanceOf(ScheduledTaskRun::class, $run);
        $tracker->end($run, ScheduledTaskRunOutcome::Error);

        self::assertSame(['finished', self::TASK, ScheduledTaskRunOutcome::Error, 0.0], $writer->calls[1]);
        self::assertSame([['warning', 'Scheduled task run was not recorded.']], $this->logger->records);
    }

    public function testFailingCatalogIsLoggedAndIsNoRun(): void
    {
        $writer = new RecordingRunWriter();
        $tracker = new ScheduledTaskRunTracker(new ThrowingCatalog(), $this->recorder, $writer, $this->clock, $this->logger);

        self::assertNull($tracker->begin($this->point()));
        self::assertSame([], $writer->calls);
        self::assertSame([['warning', 'Scheduled task run was not recorded.']], $this->logger->records);
    }

    public function testFailingClockIsLoggedAndIsNoRun(): void
    {
        $writer = new RecordingRunWriter();
        $tracker = new ScheduledTaskRunTracker($this->catalog, $this->recorder, $writer, new ThrowingClock(), $this->logger);

        self::assertNull($tracker->begin($this->point()));
        self::assertSame([], $writer->calls);
        self::assertSame([['warning', 'Scheduled task run was not recorded.']], $this->logger->records);
    }

    public function testFailingClockAtTheEndStillFinishesTheRunWithoutAnSloEvent(): void
    {
        $writer = new RecordingRunWriter();
        $tracker = new ScheduledTaskRunTracker($this->catalog, $this->recorder, $writer, new ThrowingClock(1), $this->logger);

        $run = $tracker->begin($this->point());
        self::assertInstanceOf(ScheduledTaskRun::class, $run);
        $tracker->end($run, ScheduledTaskRunOutcome::Success);

        self::assertSame([['started', self::TASK], ['finished', self::TASK, ScheduledTaskRunOutcome::Success, 0.0]], $writer->calls);
        self::assertSame([], $this->recorder->inputs);
        self::assertSame([['warning', 'Scheduled task run was not recorded.']], $this->logger->records);
    }

    private function tracker(RecordingRunWriter $writer): ScheduledTaskRunTracker
    {
        return new ScheduledTaskRunTracker($this->catalog, $this->recorder, $writer, $this->clock, $this->logger);
    }

    private function point(): PointId
    {
        return ScheduledTaskPoint::forService('app.cleanup', '__invoke');
    }
}
