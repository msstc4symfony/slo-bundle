<?php

declare(strict_types=1);

namespace Msstc4Symfony\SloBundle\Test\Unit\Infrastructure\Console;

use Msstc4Symfony\SloBundle\Application\Attribute\Availability;
use Msstc4Symfony\SloBundle\Application\Attribute\Slo;
use Msstc4Symfony\SloBundle\Application\Discovery\CatalogAssembler;
use Msstc4Symfony\SloBundle\Application\Discovery\ScheduledTaskPoint;
use Msstc4Symfony\SloBundle\Application\Port\ScheduledTaskRunOutcome;
use Msstc4Symfony\SloBundle\Application\ScheduledTask\ScheduledTaskRunTracker;
use Msstc4Symfony\SloBundle\Infrastructure\Catalog\CompiledSloCatalog;
use Msstc4Symfony\SloBundle\Infrastructure\Console\ConsoleCommandRunListener;
use Msstc4Symfony\SloBundle\Infrastructure\Scheduler\ScheduledTaskMessage;
use Msstc4Symfony\SloBundle\Infrastructure\Scheduler\ScheduledTaskRuns;
use Msstc4Symfony\SloBundle\Test\Fixtures\Console\FakeProcessEnvironment;
use Msstc4Symfony\SloBundle\Test\Unit\Application\Catalog\CatalogFixture;
use Msstc4Symfony\SloBundle\Test\Unit\Application\Operation\FakeClock;
use Msstc4Symfony\SloBundle\Test\Unit\Infrastructure\Scheduler\ExpectedFailureStub;
use Msstc4Symfony\SloBundle\Test\Unit\Infrastructure\Scheduler\RecordingEventRecorder;
use Msstc4Symfony\SloBundle\Test\Unit\Infrastructure\Scheduler\RecordingRunWriter;
use Msstc4Symfony\SloBundle\Test\Unit\Infrastructure\Symfony\RecordingLogger;
use Override;
use PHPUnit\Framework\Attributes\RequiresMethod;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Event\ConsoleTerminateEvent;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Messenger\Envelope;

final class ConsoleCommandRunListenerTest extends TestCase
{
    private const TASK = 'command:app:close-day';

    private RecordingRunWriter $writer;

    private FakeProcessEnvironment $environment;

    private ?ScheduledTaskRuns $messengerRuns = null;

    private RecordingLogger $logger;

    private ConsoleCommandRunListener $listener;

    private EventDispatcher $dispatcher;

    private CompiledSloCatalog $catalog;

    #[Override]
    protected function setUp(): void
    {
        $this->catalog = CatalogFixture::build(static function (CatalogAssembler $assembler): void {
            $assembler->declare(ScheduledTaskPoint::forCommand('app:close-day'), new Slo('close-day.run', [new Availability(99)], deadline: '2m'));
        });
        $this->environment = new FakeProcessEnvironment();
        $this->logger = new RecordingLogger();
        $this->listen(new RecordingRunWriter(), $this->logger);
    }

    public function testNonInteractiveTopLevelRunIsMeasured(): void
    {
        $command = new Command('app:close-day');

        $this->start($command);
        $this->terminate($command, 0);
        $this->start($command);
        $this->terminate($command, 1);

        self::assertSame([
            ['started', self::TASK],
            ['finished', self::TASK, ScheduledTaskRunOutcome::Success, 0.0],
            ['started', self::TASK],
            ['finished', self::TASK, ScheduledTaskRunOutcome::Error, 0.0],
        ], $this->writer->calls);
        self::assertSame([], $this->logger->records);
    }

    public function testRunWithATerminalOnStdinIsNotMeasured(): void
    {
        $this->environment->terminal = true;

        $this->runCommand(new Command('app:close-day'), 0);

        self::assertSame([], $this->writer->calls);
    }

    public function testRunOutsideTheCliSapiIsNotMeasured(): void
    {
        $this->environment->cli = false;

        $this->runCommand(new Command('app:close-day'), 0);

        self::assertSame([], $this->writer->calls);
    }

    #[RequiresMethod(Envelope::class, 'getMessage')]
    public function testCommandRunWhileAMessengerTaskRunIsInProgressIsNotMeasured(): void
    {
        $runs = $this->messengerRuns;
        self::assertInstanceOf(ScheduledTaskRuns::class, $runs);
        $message = new RunCommandMessage('app:close-day');
        $runs->start(new Envelope($message));
        self::assertTrue($runs->hasRunInProgress());

        $this->runCommand(new Command('app:close-day'), 0);
        $runs->succeeded($message);

        self::assertSame([
            ['started', self::TASK],
            ['finished', self::TASK, ScheduledTaskRunOutcome::Success, 0.0],
        ], $this->writer->calls);
        self::assertFalse($runs->hasRunInProgress());
        self::assertSame([], $this->logger->records);
    }

    public function testRunWithoutMessengerIsMeasured(): void
    {
        $this->listen(new RecordingRunWriter(), $this->logger, messenger: false);

        $this->runCommand(new Command('app:close-day'), 0);

        self::assertSame([
            ['started', self::TASK],
            ['finished', self::TASK, ScheduledTaskRunOutcome::Success, 0.0],
        ], $this->writer->calls);
    }

    public function testNestedCommandIsNotMeasured(): void
    {
        $outer = new Command('messenger:consume');
        $inner = new Command('app:close-day');

        $this->start($outer);
        $this->runCommand($inner, 0);
        $this->terminate($outer, 0);

        self::assertSame([], $this->writer->calls);
    }

    public function testANestedCommandThatFailsLeavesTheOuterRunIntact(): void
    {
        $outer = new Command('app:close-day');

        $this->start($outer);
        $this->runCommand(new Command('cache:pool:clear'), 1);
        $this->terminate($outer, 0);

        self::assertSame([
            ['started', self::TASK],
            ['finished', self::TASK, ScheduledTaskRunOutcome::Success, 0.0],
        ], $this->writer->calls);
    }

    public function testTerminateOfACommandThatNeverStartedIsIgnored(): void
    {
        $outer = new Command('app:close-day');

        $this->start($outer);
        $this->terminate(new Command('app:close-day'), 1);
        self::assertSame([['started', self::TASK]], $this->writer->calls);

        $this->terminate($outer, 0);
        self::assertSame([
            ['started', self::TASK],
            ['finished', self::TASK, ScheduledTaskRunOutcome::Success, 0.0],
        ], $this->writer->calls);
    }

    public function testADisabledCommandIsNoRun(): void
    {
        $this->dispatcher->addListener(ConsoleEvents::COMMAND, static function (ConsoleCommandEvent $event): void {
            $event->disableCommand();
        }, 0);
        $command = new Command('app:close-day');

        $this->runCommand($command, ConsoleCommandEvent::RETURN_CODE_DISABLED);

        self::assertSame([], $this->writer->calls);
        self::assertSame([], $this->logger->records);
    }

    public function testAListenerChangingTheExitCodeIsRespected(): void
    {
        $this->dispatcher->addListener(ConsoleEvents::TERMINATE, static function (ConsoleTerminateEvent $event): void {
            $event->setExitCode(0);
        }, 0);

        $this->runCommand(new Command('app:close-day'), 1);

        self::assertSame([
            ['started', self::TASK],
            ['finished', self::TASK, ScheduledTaskRunOutcome::Success, 0.0],
        ], $this->writer->calls);
    }

    public function testUnmonitoredCommandWritesNothing(): void
    {
        $this->runCommand(new Command('app:other'), 1);

        self::assertSame([], $this->writer->calls);
        self::assertSame([], $this->logger->records);
    }

    public function testAThrowingStartIsLoggedAndTheFrameStillBalances(): void
    {
        $trackerLogger = new ThrowingLogger();
        $this->listen(new RecordingRunWriter(failOnStarted: true), $trackerLogger);

        $this->runCommand(new Command('app:close-day'), 0);
        self::assertSame([], $this->writer->calls);
        self::assertSame([['warning', ScheduledTaskRunTracker::NOT_RECORDED]], $this->logger->records);

        $trackerLogger->throwing = false;
        $this->runCommand(new Command('app:close-day'), 0);
        self::assertSame([['finished', self::TASK, ScheduledTaskRunOutcome::Success, 0.0]], $this->writer->calls);
    }

    public function testAThrowingFinishIsLoggedAndTheFrameStillBalances(): void
    {
        $trackerLogger = new ThrowingLogger();
        $this->listen(new RecordingRunWriter(failOnFinished: true), $trackerLogger);

        $this->runCommand(new Command('app:close-day'), 1);
        self::assertSame([['warning', ScheduledTaskRunTracker::NOT_RECORDED]], $this->logger->records);

        $trackerLogger->throwing = false;
        $this->runCommand(new Command('app:close-day'), 0);
        self::assertSame([['started', self::TASK], ['started', self::TASK]], $this->writer->calls);
    }

    private function listen(RecordingRunWriter $writer, LoggerInterface $trackerLogger, bool $messenger = true): void
    {
        $this->writer = $writer;
        $tracker = new ScheduledTaskRunTracker($this->catalog, new RecordingEventRecorder(), $writer, new FakeClock(0), $trackerLogger);
        $this->messengerRuns = $messenger
            ? new ScheduledTaskRuns($tracker, $this->catalog, new ExpectedFailureStub(), $this->logger, new ScheduledTaskMessage())
            : null;
        $this->listener = new ConsoleCommandRunListener($tracker, $this->environment, $this->logger, $this->messengerRuns);
        $this->dispatcher = new EventDispatcher();
        $this->dispatcher->addListener(ConsoleEvents::COMMAND, $this->listener->onCommand(...), -2048);
        $this->dispatcher->addListener(ConsoleEvents::TERMINATE, $this->listener->onTerminate(...), -2048);
    }

    private function runCommand(Command $command, int $exitCode): void
    {
        $this->start($command);
        $this->terminate($command, $exitCode);
    }

    private function start(Command $command): void
    {
        $this->dispatcher->dispatch(new ConsoleCommandEvent($command, new ArrayInput([]), new NullOutput()), ConsoleEvents::COMMAND);
    }

    private function terminate(Command $command, int $exitCode): void
    {
        $this->dispatcher->dispatch(new ConsoleTerminateEvent($command, new ArrayInput([]), new NullOutput(), $exitCode), ConsoleEvents::TERMINATE);
    }
}
