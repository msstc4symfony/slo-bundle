<?php

declare(strict_types=1);

namespace Msstc4Symfony\SloBundle\Test\Integration\Kernel;

use Msstc4Symfony\MetricsBundle\Application\Port\MetricStorageInterface;
use Msstc4Symfony\SloBundle\Test\Fixtures\Console\ErrorExitCodeResetListener;
use Msstc4Symfony\SloBundle\Test\Fixtures\Console\FakeProcessEnvironment;
use Override;
use PHPUnit\Framework\Attributes\RequiresMethod;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Messenger\MessageBusInterface;

#[RequiresMethod(MessageBusInterface::class, 'dispatch')]
final class ConsoleSloKernelTest extends KernelTestCase
{
    private const TASK = 'command:app:close-day';

    private const RUN = '/^symfony_slo_scheduled_task_(started_total|finished_total|duration_seconds_count)\{application="test",component="test",task="((?:[^"\\\\]|\\\\.)+)"(?:,outcome="([a-z_]+)")?\} (\S+)$/m';

    #[Override]
    protected function setUp(): void
    {
        (new Filesystem())->remove(ConsoleSloTestKernel::cacheRoot());
        self::bootKernel();
    }

    #[Override]
    protected function tearDown(): void
    {
        parent::tearDown();
        (new Filesystem())->remove(ConsoleSloTestKernel::cacheRoot());
    }

    public function testSuccessfulRunIsAGoodEventAndAFinishedRun(): void
    {
        $this->runConsole('app:close-day');

        self::assertSame(['day.close|availability|good' => 1], $this->counts());
        self::assertSame([
            'duration_seconds_count|' . self::TASK . '|success' => 1,
            'finished_total|' . self::TASK . '|success' => 1,
            'started_total|' . self::TASK => 1,
        ], $this->runs());
    }

    public function testSuccessfulRunRecordsTheLastStartTime(): void
    {
        $before = microtime(true);
        $this->runConsole('app:close-day');

        if (preg_match('/^symfony_slo_scheduled_task_last_started_timestamp_seconds\{application="test",component="test",task="command:app:close-day"\} (\S+)$/m', $this->export(), $m) !== 1) {
            self::fail('The last-started gauge of command:app:close-day is not exported.');
        }
        $value = (float) $m[1];
        self::assertGreaterThanOrEqual(floor($before), $value);
        self::assertLessThanOrEqual(microtime(true) + 1, $value);
    }

    public function testFailingRunIsABadEvent(): void
    {
        $this->runConsole('app:close-day', ['--fail' => true], 1);

        self::assertSame(['day.close|availability|bad' => 1], $this->counts());
        self::assertSame(1, $this->runs()['finished_total|' . self::TASK . '|error'] ?? 0);
        self::assertSame(1, $this->runs()['started_total|' . self::TASK] ?? 0);
    }

    public function testACommandRunThroughRunCommandMessageInsideACommandIsCountedOnce(): void
    {
        $this->runConsole('app:run-task');

        self::assertSame(['day.close|availability|good' => 1], $this->counts());
        self::assertSame([
            'duration_seconds_count|' . self::TASK . '|success' => 1,
            'finished_total|' . self::TASK . '|success' => 1,
            'started_total|' . self::TASK => 1,
        ], $this->runs());
    }

    public function testARunCommandMessageDispatchedWithoutAConsoleCommandIsCountedOnce(): void
    {
        $this->service(MessageBusInterface::class)->dispatch(new RunCommandMessage('app:close-day'));

        self::assertSame(['day.close|availability|good' => 1], $this->counts());
        self::assertSame([
            'duration_seconds_count|' . self::TASK . '|success' => 1,
            'finished_total|' . self::TASK . '|success' => 1,
            'started_total|' . self::TASK => 1,
        ], $this->runs());
    }

    public function testInteractiveRunIsNotMeasured(): void
    {
        $this->service(FakeProcessEnvironment::class)->terminal = true;

        $this->runConsole('app:close-day');

        self::assertSame([], $this->counts());
        self::assertSame([], $this->runs());
    }

    public function testThrownExceptionIsABadEventAndReachesTheCallerUnchanged(): void
    {
        self::assertNotNull(self::$kernel);
        $application = new Application(self::$kernel);
        $application->setAutoExit(false);
        $application->setCatchExceptions(false);

        try {
            $application->run(new ArrayInput(['command' => 'app:close-day', '--throw' => true]), new NullOutput());
            self::fail('The command exception was swallowed.');
        } catch (RuntimeException $e) {
            self::assertSame(RuntimeException::class, $e::class);
            self::assertSame('day close failed', $e->getMessage());
        }

        self::assertSame(['day.close|availability|bad' => 1], $this->counts());
        self::assertSame(1, $this->runs()['finished_total|' . self::TASK . '|error'] ?? 0);
    }

    public function testAnErrorListenerResettingTheExitCodeMakesTheRunASuccess(): void
    {
        $this->service(ErrorExitCodeResetListener::class)->enabled = true;

        $this->runConsole('app:close-day', ['--throw' => true]);

        self::assertSame(['day.close|availability|good' => 1], $this->counts());
        self::assertSame(1, $this->runs()['finished_total|' . self::TASK . '|success'] ?? 0);
    }

    #[Override]
    protected static function getKernelClass(): string
    {
        return ConsoleSloTestKernel::class;
    }

    /**
     * @param array<string, bool> $options
     */
    private function runConsole(string $command, array $options = [], int $exitCode = 0): void
    {
        self::assertNotNull(self::$kernel);
        $application = new Application(self::$kernel);
        $application->setAutoExit(false);

        $tester = new ApplicationTester($application);

        self::assertSame($exitCode, $tester->run(['command' => $command, ...$options]));
    }

    /**
     * @return array<string, int>
     */
    private function counts(): array
    {
        return SloEventsExport::counts($this->export());
    }

    /**
     * @return array<string, int> "<sample>|<task>[|<outcome>]" => value, sorted by key
     */
    private function runs(): array
    {
        preg_match_all(self::RUN, $this->export(), $matches, PREG_SET_ORDER);
        $runs = [];
        foreach ($matches as $match) {
            $key = $match[1] . '|' . stripslashes($match[2]) . ($match[3] !== '' ? '|' . $match[3] : '');
            $runs[$key] = (int) $match[4];
        }
        ksort($runs);

        return $runs;
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $id
     *
     * @return T
     */
    private function service(string $id): object
    {
        $service = self::getContainer()->get($id);
        self::assertInstanceOf($id, $service);

        return $service;
    }

    private function export(): string
    {
        $storage = self::getContainer()->get(MetricStorageInterface::class);
        self::assertInstanceOf(MetricStorageInterface::class, $storage);

        return $storage->export()->body;
    }
}
