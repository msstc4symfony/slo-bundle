<?php

declare(strict_types=1);

namespace Msstc4Symfony\SloBundle\Test\Integration\Kernel;

use Msstc4Symfony\MetricsBundle\Application\Port\MetricStorageInterface;
use Msstc4Symfony\SloBundle\Test\Fixtures\MessageTask\FailureSwitch;
use Msstc4Symfony\SloBundle\Test\Fixtures\MessageTask\PlainMessage;
use Msstc4Symfony\SloBundle\Test\Fixtures\MessageTask\SyncPrices;
use Override;
use PHPUnit\Framework\Attributes\RequiresMethod;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\TransportNamesStamp;
use Symfony\Component\Scheduler\Messenger\ServiceCallMessage;

#[RequiresMethod(MessageBusInterface::class, 'dispatch')]
final class MessageTaskKernelTest extends KernelTestCase
{
    private const TASK = 'message:' . SyncPrices::class;

    private const SYNC = 'command:app:sync-partners';

    private const RUN = '/^symfony_slo_scheduled_task_(started_total|finished_total|duration_seconds_count|last_started_timestamp_seconds)\{application="test",component="test",task="((?:[^"\\\\]|\\\\.)+)"(?:,outcome="([a-z_]+)")?\} (\S+)$/m';

    #[Override]
    protected function setUp(): void
    {
        (new Filesystem())->remove(MessageTaskRunTestKernel::cacheRoot());
        self::bootKernel();
    }

    #[Override]
    protected function tearDown(): void
    {
        Clock::set(new NativeClock());
        parent::tearDown();
        (new Filesystem())->remove(MessageTaskRunTestKernel::cacheRoot());
    }

    public function testMarkedMessageConsumedByAWorkerIsOneSuccessfulRun(): void
    {
        $this->dispatch(new SyncPrices());
        $this->consume(MessageTaskRunTestKernel::ASYNC, 1);

        self::assertSame([
            'duration_seconds_count|' . self::TASK . '|success' => 1,
            'finished_total|' . self::TASK . '|success' => 1,
            'last_started_timestamp_seconds|' . self::TASK => 1,
            'started_total|' . self::TASK => 1,
        ], $this->runs());
        self::assertSame(['sync-prices|availability|good' => 1], $this->counts());
    }

    public function testMarkedMessageDispatchedInlineIsARun(): void
    {
        $this->dispatch(new SyncPrices(), new TransportNamesStamp([MessageTaskRunTestKernel::SYNC]));

        self::assertSame([
            'duration_seconds_count|' . self::TASK . '|success' => 1,
            'finished_total|' . self::TASK . '|success' => 1,
            'last_started_timestamp_seconds|' . self::TASK => 1,
            'started_total|' . self::TASK => 1,
        ], $this->runs());
        self::assertSame(['sync-prices|availability|good' => 1], $this->counts());
    }

    public function testFailingMarkedMessageIsAnErrorRun(): void
    {
        $failures = self::getContainer()->get(FailureSwitch::class);
        self::assertInstanceOf(FailureSwitch::class, $failures);
        $failures->failing = true;

        try {
            $this->dispatch(new SyncPrices(), new TransportNamesStamp([MessageTaskRunTestKernel::SYNC]));
            self::fail('The failure must reach the caller.');
        } catch (HandlerFailedException $failure) {
            self::assertSame('Price sync failed.', $failure->getPrevious()?->getMessage());
        }

        self::assertSame([
            'duration_seconds_count|' . self::TASK . '|error' => 1,
            'finished_total|' . self::TASK . '|error' => 1,
            'last_started_timestamp_seconds|' . self::TASK => 1,
            'started_total|' . self::TASK => 1,
        ], $this->runs());
        self::assertSame(1, $this->counts()['sync-prices|availability|bad'] ?? 0);
    }

    #[RequiresMethod(ServiceCallMessage::class, 'getServiceId')]
    public function testMessageFromTheSchedulerTransportIsMeasured(): void
    {
        $this->consumeReports();

        self::assertSame(1, $this->runs()['started_total|' . self::TASK] ?? 0);
        self::assertSame(1, $this->runs()['finished_total|' . self::TASK . '|success'] ?? 0);
        self::assertSame(1, $this->runs()['last_started_timestamp_seconds|' . self::TASK] ?? 0);
    }

    #[RequiresMethod(ServiceCallMessage::class, 'getServiceId')]
    public function testRunCommandMessageInAHandBuiltScheduleRecordsTheConsolePoint(): void
    {
        $this->consumeReports();

        self::assertSame(1, $this->runs()['started_total|' . self::SYNC] ?? 0);
        self::assertSame(1, $this->runs()['finished_total|' . self::SYNC . '|success'] ?? 0);
        self::assertSame(['partners.sync|availability|good' => 1, 'sync-prices|availability|good' => 1], $this->counts());
    }

    /**
     * RunCommandMessageHandler runs the command as a top-level console command; the console listener must leave the
     * run to the Messenger path. Needs Messenger and Console only.
     */
    public function testRunCommandMessageHandledInlineIsOneRun(): void
    {
        $this->dispatch(new RunCommandMessage('app:sync-partners'));

        self::assertSame([
            'duration_seconds_count|' . self::SYNC . '|success' => 1,
            'finished_total|' . self::SYNC . '|success' => 1,
            'last_started_timestamp_seconds|' . self::SYNC => 1,
            'started_total|' . self::SYNC => 1,
        ], $this->runs());
        self::assertSame(['partners.sync|availability|good' => 1], $this->counts());
    }

    public function testUnmarkedMessageWritesNoRunMetrics(): void
    {
        $this->dispatch(new PlainMessage());
        $this->consume(MessageTaskRunTestKernel::ASYNC, 1);

        self::assertSame([], $this->runs());
        self::assertSame([], $this->counts(), 'a Messenger message SLO is computed by the rules from the Messenger metrics');
    }

    #[Override]
    protected static function getKernelClass(): string
    {
        return MessageTaskRunTestKernel::class;
    }

    private function dispatch(object $message, TransportNamesStamp ...$stamps): void
    {
        $bus = self::getContainer()->get(MessageBusInterface::class);
        self::assertInstanceOf(MessageBusInterface::class, $bus);
        $bus->dispatch($message, $stamps);
    }

    /**
     * Both tasks of the schedule are due an hour after the worker starts; its sleeps advance the mock clock.
     */
    private function consumeReports(): void
    {
        Clock::set(new MockClock('2026-12-09 10:00:00 UTC'));
        $this->consume('scheduler_reports', 2, ['--time-limit' => 7200, '--sleep' => 60]);
    }

    /**
     * Through Application::run(), as bin/console does: messenger:consume is then the outer console command.
     *
     * @param positive-int $limit
     * @param array<string, int> $options
     */
    private function consume(string $transport, int $limit, array $options = ['--time-limit' => 10]): void
    {
        self::assertNotNull(self::$kernel);
        $application = new Application(self::$kernel);
        $application->setAutoExit(false);

        $consume = new ApplicationTester($application);
        $consume->run(['command' => 'messenger:consume', 'receivers' => [$transport], '--limit' => $limit, ...$options]);
        $consume->assertCommandIsSuccessful();
    }

    /**
     * @return array<string, int>
     */
    private function counts(): array
    {
        return SloEventsExport::counts($this->export());
    }

    /**
     * Gauges count as 1 when set: their value is a timestamp.
     *
     * @return array<string, int> "<sample>|<task>[|<outcome>]" => value, sorted by key
     */
    private function runs(): array
    {
        preg_match_all(self::RUN, $this->export(), $matches, PREG_SET_ORDER);
        $runs = [];
        foreach ($matches as $match) {
            $key = $match[1] . '|' . stripslashes($match[2]) . ($match[3] !== '' ? '|' . $match[3] : '');
            $runs[$key] = $match[1] === 'last_started_timestamp_seconds' ? (int) ((float) $match[4] > 0) : (int) $match[4];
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
