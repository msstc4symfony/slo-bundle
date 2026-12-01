<?php

declare(strict_types=1);

namespace Msstc4Symfony\SloBundle\Test\Integration\Kernel;

use Msstc4Symfony\MetricsBundle\Application\Port\MetricStorageInterface;
use Msstc4Symfony\SloBundle\Test\Fixtures\Console\FakeProcessEnvironment;
use Override;
use PHPUnit\Framework\Attributes\RequiresMethod;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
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
        FakeProcessEnvironment::$terminal = false;
        self::bootKernel();
    }

    #[Override]
    protected function tearDown(): void
    {
        FakeProcessEnvironment::$terminal = false;
        parent::tearDown();
        (new Filesystem())->remove(ConsoleSloTestKernel::cacheRoot());
    }

    public function testSuccessfulRunIsAGoodEventAndAFinishedRun(): void
    {
        $this->runCommand('app:close-day');

        self::assertSame(['day.close|availability|good' => 1], $this->counts());
        self::assertSame([
            'duration_seconds_count|' . self::TASK . '|success' => 1,
            'finished_total|' . self::TASK . '|success' => 1,
            'started_total|' . self::TASK => 1,
        ], $this->runs());
    }

    public function testFailingRunIsABadEvent(): void
    {
        $this->runCommand('app:close-day', ['--fail' => true], 1);

        self::assertSame(['day.close|availability|bad' => 1], $this->counts());
        self::assertSame(1, $this->runs()['finished_total|' . self::TASK . '|error'] ?? 0);
        self::assertSame(1, $this->runs()['started_total|' . self::TASK] ?? 0);
    }

    public function testACommandRunThroughRunCommandMessageInsideACommandIsCountedOnce(): void
    {
        $this->runCommand('app:run-task');

        self::assertSame(['day.close|availability|good' => 1], $this->counts());
        self::assertSame([
            'duration_seconds_count|' . self::TASK . '|success' => 1,
            'finished_total|' . self::TASK . '|success' => 1,
            'started_total|' . self::TASK => 1,
        ], $this->runs());
    }

    public function testInteractiveRunIsNotMeasured(): void
    {
        FakeProcessEnvironment::$terminal = true;

        $this->runCommand('app:close-day');

        self::assertSame([], $this->counts());
        self::assertSame([], $this->runs());
    }

    #[Override]
    protected static function getKernelClass(): string
    {
        return ConsoleSloTestKernel::class;
    }

    /**
     * @param array<string, bool> $options
     */
    private function runCommand(string $command, array $options = [], int $exitCode = 0): void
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

    private function export(): string
    {
        $storage = self::getContainer()->get(MetricStorageInterface::class);
        self::assertInstanceOf(MetricStorageInterface::class, $storage);

        return $storage->export()->body;
    }
}
