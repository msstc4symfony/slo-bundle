<?php

declare(strict_types=1);

namespace Msstc4Symfony\SloBundle\Test\Integration\Kernel;

use Cron\CronExpression;
use Override;
use PHPUnit\Framework\Attributes\RequiresMethod;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;

/**
 * The stopped-after derivation must hash a hashed cron with the message string Symfony's AddScheduleMessengerPass
 * builds, or it walks another schedule than the one that runs.
 */
#[RequiresMethod(Schedule::class, 'add')]
#[RequiresMethod(CronExpression::class, 'getExpression')]
final class HashedCronContextTest extends KernelTestCase
{
    #[Override]
    protected function setUp(): void
    {
        (new Filesystem())->remove(HashedCronTestKernel::cacheRoot());
        self::bootKernel();
    }

    #[Override]
    protected function tearDown(): void
    {
        parent::tearDown();
        (new Filesystem())->remove(HashedCronTestKernel::cacheRoot());
    }

    public function testDerivedTriggersEqualTheTriggersSymfonyCompiled(): void
    {
        $schedule = self::getContainer()->get('scheduler.provider.default');
        self::assertInstanceOf(Schedule::class, $schedule);
        $compiled = array_map(static fn (RecurringMessage $message): string => (string) $message->getTrigger(), $schedule->getRecurringMessages());
        sort($compiled, SORT_STRING);

        self::assertCount(4, $compiled);
        self::assertSame($compiled, self::getContainer()->getParameter(HashedCronTestKernel::TRIGGERS));
    }

    #[Override]
    protected static function getKernelClass(): string
    {
        return HashedCronTestKernel::class;
    }
}
