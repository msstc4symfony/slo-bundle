<?php

declare(strict_types=1);

namespace Msstc4Symfony\SloBundle\Test\Unit\DependencyInjection\CompilerPass\Discovery;

use Cron\CronExpression;
use Msstc4Symfony\SloBundle\DependencyInjection\CompilerPass\Discovery\ScheduleInterval;
use Msstc4Symfony\SloBundle\DependencyInjection\CompilerPass\Discovery\TaskMessageContext;
use Msstc4Symfony\SloBundle\Domain\ValueObject\StoppedAfter;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Scheduler\RecurringMessage;

final class ScheduleIntervalTest extends TestCase
{
    private string $defaultTimezone;

    #[Override]
    protected function setUp(): void
    {
        $this->defaultTimezone = date_default_timezone_get();
    }

    #[Override]
    protected function tearDown(): void
    {
        date_default_timezone_set($this->defaultTimezone);
    }

    /**
     * @return iterable<string, array{int|string, string}>
     */
    public static function frequencies(): iterable
    {
        yield 'seconds' => [15, '6m'];
        yield 'relative string' => ['1 day', '30h'];
        yield 'ISO-8601 duration' => ['PT1H', '75m'];
    }

    #[DataProvider('frequencies')]
    public function testAPeriodicTaskWaitsOneFrequencyPlusGrace(int|string $frequency, string $expected): void
    {
        $this->requireScheduler();

        self::assertSame($expected, $this->interval(['trigger' => 'every', 'frequency' => $frequency]));
    }

    public function testAMonthlyPeriodicTaskWaitsTheLongestMonth(): void
    {
        $this->requireScheduler();

        $interval = ScheduleInterval::of(['trigger' => 'every', 'frequency' => '1 month'], '@app.task');

        self::assertInstanceOf(StoppedAfter::class, $interval);
        self::assertSame(55800, $interval->minutes);
    }

    public function testAPeriodicTaskWithAnEndHasNoInterval(): void
    {
        self::assertNull(ScheduleInterval::of(['trigger' => 'every', 'frequency' => 60, 'until' => '2030-01-01'], '@app.task'));
    }

    public function testAPeriodicTaskStartingLaterKeepsItsFrequency(): void
    {
        $this->requireScheduler();

        self::assertSame('75m', $this->interval(['trigger' => 'every', 'frequency' => 3600, 'from' => '2027-06-01T00:00:00Z']));
    }

    public function testJitterIsAdded(): void
    {
        $this->requireScheduler();

        self::assertSame('76m', $this->interval(['trigger' => 'every', 'frequency' => 3600, 'jitter' => 60]));
    }

    public function testAWeekdayCronCoversTheWeekend(): void
    {
        $this->requireCron();

        self::assertSame('90h', $this->interval(['trigger' => 'cron', 'expression' => '0 9 * * 1-5']));
    }

    /**
     * @return iterable<string, array{string, string|null, string}>
     */
    public static function crons(): iterable
    {
        yield 'daily' => ['0 3 * * *', null, '30h'];
        yield 'every five minutes' => ['*/5 * * * *', null, '10m'];
        yield 'daily in a DST timezone' => ['0 3 * * *', 'Europe/Berlin', '31h'];
    }

    #[DataProvider('crons')]
    public function testACronWaitsItsLongestGapPlusGrace(string $expression, ?string $timezone, string $expected): void
    {
        $this->requireCron();

        self::assertSame($expected, $this->interval(['trigger' => 'cron', 'expression' => $expression, 'timezone' => $timezone]));
    }

    /**
     * @return iterable<string, array{non-empty-string, string}>
     */
    public static function defaultTimezones(): iterable
    {
        yield 'UTC' => ['UTC', '30h'];
        yield 'DST' => ['Europe/Berlin', '31h'];
    }

    /**
     * @param non-empty-string $timezone
     */
    #[DataProvider('defaultTimezones')]
    public function testACronWithoutTimezoneRunsInThePhpDefaultTimezone(string $timezone, string $expected): void
    {
        $this->requireCron();
        date_default_timezone_set($timezone);

        self::assertSame($expected, $this->interval(['trigger' => 'cron', 'expression' => '0 3 * * *']));
    }

    public function testAPeriodicTaskIgnoresTheDefaultTimezone(): void
    {
        $this->requireScheduler();
        date_default_timezone_set('Europe/Berlin');

        self::assertSame('6m', $this->interval(['trigger' => 'every', 'frequency' => 15]));
    }

    public function testAMonthlyCronWaitsTheLongestMonth(): void
    {
        $this->requireCron();

        $interval = ScheduleInterval::of(['trigger' => 'cron', 'expression' => '0 0 1 * *'], '@app.task');

        self::assertInstanceOf(StoppedAfter::class, $interval);
        self::assertSame(55800, $interval->minutes);
        self::assertSame('930h', $interval->toString());
    }

    public function testAWeekdayPatternIsWalkedOverItsWholeCalendarCycle(): void
    {
        $this->requireCron();

        // A fifth Friday in January or July can be 1281 days apart, beyond 400 days; a 4-year walk sees 227 days.
        self::assertNull(ScheduleInterval::of(['trigger' => 'cron', 'expression' => '0 0 * 1,7 5#5'], '@app.task'));
    }

    public function testPlainWeekdaysInEveryMonthKeepTheirWeeklyGap(): void
    {
        $this->requireCron();

        self::assertSame('90h', $this->interval(['trigger' => 'cron', 'expression' => '0 9 * * 1-5']));
    }

    public function testWeekdaysOfRestrictedMonthsWaitFromJulyToJanuary(): void
    {
        $this->requireCron();

        // Friday 30 July 2027 to Monday 3 January 2028: 157 days, plus a quarter.
        self::assertSame('4710h', $this->interval(['trigger' => 'cron', 'expression' => '0 9 * 1,7 1-5']));
    }

    public function testAHashedCronResolvesWithTheMessageAsContext(): void
    {
        $this->requireCron();

        self::assertSame('30h', $this->interval(['trigger' => 'cron', 'expression' => '#midnight']));
    }

    public function testWithoutTheSchedulerNoIntervalIsDerived(): void
    {
        if (class_exists(RecurringMessage::class)) {
            self::markTestSkipped('symfony/scheduler is installed.');
        }

        self::assertNull(ScheduleInterval::of(['trigger' => 'every', 'frequency' => 60], '@app.task'));
        self::assertNull(ScheduleInterval::of(['trigger' => 'cron', 'expression' => '0 3 * * *'], '@app.task'));
        self::assertNull(TaskMessageContext::of(new ContainerBuilder(), 'app.task', ['trigger' => 'cron', 'expression' => '#midnight']));
    }

    public function testAnUnparsableCronHasNoInterval(): void
    {
        $this->requireCron();

        self::assertNull(ScheduleInterval::of(['trigger' => 'cron', 'expression' => 'not a cron'], '@app.task'));
    }

    /**
     * @param array<string, mixed> $tag
     */
    private function interval(array $tag): ?string
    {
        return ScheduleInterval::of($tag, '@app.task')?->toString();
    }

    private function requireScheduler(): void
    {
        if (!class_exists(RecurringMessage::class)) {
            self::markTestSkipped('symfony/scheduler is not installed.');
        }
    }

    private function requireCron(): void
    {
        $this->requireScheduler();
        if (!class_exists(CronExpression::class)) {
            self::markTestSkipped('dragonmantank/cron-expression is not installed.');
        }
    }
}
