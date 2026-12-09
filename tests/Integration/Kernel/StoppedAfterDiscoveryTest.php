<?php

declare(strict_types=1);

namespace Msstc4Symfony\SloBundle\Test\Integration\Kernel;

use Msstc4Symfony\SloBundle\Application\Catalog\List\Action;
use Msstc4Symfony\SloBundle\Application\Catalog\List\Row;
use Override;
use PHPUnit\Framework\Attributes\RequiresMethod;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Scheduler\Schedule;

#[RequiresMethod(Schedule::class, 'add')]
final class StoppedAfterDiscoveryTest extends KernelTestCase
{
    #[Override]
    protected function setUp(): void
    {
        (new Filesystem())->remove(StoppedAfterTestKernel::cacheRoot());
        self::bootKernel();
    }

    #[Override]
    protected function tearDown(): void
    {
        parent::tearDown();
        (new Filesystem())->remove(StoppedAfterTestKernel::cacheRoot());
    }

    public function testADailyPeriodicTaskGetsADayAndAQuarter(): void
    {
        self::assertSame('30h (derived)', $this->stoppedAfter('digest.daily'));
    }

    public function testAPointWithSeveralTagsTakesTheSmallestInterval(): void
    {
        self::assertSame('75m (derived)', $this->stoppedAfter('feed.poll'));
    }

    public function testAConsoleCommandWithoutStoppedAfterHasNone(): void
    {
        self::assertSame('none (declare stoppedAfter)', $this->stoppedAfter('archive.run'));
    }

    public function testAConsoleCommandWithStoppedAfterUsesTheDeclaredValue(): void
    {
        self::assertSame('25h (declared)', $this->stoppedAfter('export.run'));
    }

    #[Override]
    protected static function getKernelClass(): string
    {
        return StoppedAfterTestKernel::class;
    }

    private function stoppedAfter(string $slo): ?string
    {
        $action = self::getContainer()->get(Action::class);
        self::assertInstanceOf(Action::class, $action);
        $rows = array_values(array_filter($action()->rows, static fn (Row $row): bool => $row->name === $slo));
        self::assertCount(1, $rows, $slo);

        return $rows[0]->stoppedAfter;
    }
}
