<?php

declare(strict_types=1);

namespace Msstc4Symfony\SloBundle\Test\Integration\DependencyInjection;

use Closure;
use Msstc4Symfony\SloBundle\Domain\Entity\SloDefinition;
use Msstc4Symfony\SloBundle\Domain\Enum\PointType;
use Msstc4Symfony\SloBundle\Domain\ValueObject\PointId;
use Msstc4Symfony\SloBundle\Domain\ValueObject\SloName;
use Msstc4Symfony\SloBundle\Infrastructure\Catalog\CompiledSloCatalog;
use Msstc4Symfony\SloBundle\Test\Fixtures\Console\CloseDayCommand;
use Msstc4Symfony\SloBundle\Test\Fixtures\Console\IgnoredCommand;
use Msstc4Symfony\SloBundle\Test\Fixtures\Console\Invalid\NamelessSloCommand;
use Msstc4Symfony\SloBundle\Test\Fixtures\Console\PlainCommand;
use Msstc4Symfony\SloBundle\Test\Fixtures\Scheduler\SyncPartnersCommand;
use Msstc4Symfony\SloBundle\Test\Integration\TestContainer;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\ContainerBuilder;

final class ConsoleCommandDiscoveryTest extends TestCase
{
    public function testCommandWithSloIsAScheduledTaskPoint(): void
    {
        $catalog = $this->catalog(static function (ContainerBuilder $container): void {
            $container->register('app.close_day', CloseDayCommand::class)->addTag('console.command');
        });

        $slo = $catalog->get(SloName::fromString('day.close'));
        self::assertInstanceOf(SloDefinition::class, $slo);
        self::assertSame(['scheduled_task:command:app:close-day'], $this->points($slo));
        self::assertSame(['command:app:close-day'], $catalog->extras()->scheduledTasks);
        self::assertSame(PointType::ScheduledTask, $slo->pointType());
    }

    public function testCommandWithoutAttributesIsNoPoint(): void
    {
        $catalog = $this->catalog(static function (ContainerBuilder $container): void {
            $container->register('app.plain', PlainCommand::class)->addTag('console.command');
        });

        self::assertSame([], $catalog->extras()->scheduledTasks);
        self::assertSame([], $catalog->all());
    }

    public function testACommandThatIsAlsoASchedulerTaskIsOnePoint(): void
    {
        $catalog = $this->catalog(static function (ContainerBuilder $container): void {
            $container->register('app.sync_partners', SyncPartnersCommand::class)
                ->addTag('console.command')
                ->addTag('scheduler.task', ['frequency' => 3600, 'trigger' => 'every'])
            ;
        });

        self::assertSame(['command:app:sync-partners'], $catalog->extras()->scheduledTasks);
        self::assertSame([], $catalog->conflicts());
        self::assertSame(['partners.sync'], array_map(static fn (SloDefinition $d): string => $d->name()->value, $catalog->all()));
        $slo = $catalog->get(SloName::fromString('partners.sync'));
        self::assertInstanceOf(SloDefinition::class, $slo);
        self::assertCount(1, $slo->objectives());
    }

    public function testTwoServicesResolvingToOneCommandNameAreOnePoint(): void
    {
        $catalog = $this->catalog(static function (ContainerBuilder $container): void {
            $container->register('app.close_day', CloseDayCommand::class)->addTag('console.command');
            $container->register('app.close_day_again', CloseDayCommand::class)->addTag('console.command');
        });

        self::assertSame(['command:app:close-day'], $catalog->extras()->scheduledTasks);
        self::assertSame([], $catalog->conflicts());
        self::assertCount(1, $this->definition($catalog, 'day.close')->objectives());
    }

    public function testIgnoredCommandIsAnIgnoredPoint(): void
    {
        $catalog = $this->catalog(static function (ContainerBuilder $container): void {
            $container->register('app.ignored', IgnoredCommand::class)->addTag('console.command');
        });

        self::assertSame(['command:app:ignored'], $catalog->extras()->scheduledTasks);
        self::assertSame([], $catalog->all());
        self::assertSame(['scheduled_task:command:app:ignored' => 'maintenance only'], $catalog->ignored());
    }

    public function testUnresolvableNameIsACompileError(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('console command declares #[Slo] or #[IgnoreMonitoring] but cannot resolve the command name');

        $this->catalog(static function (ContainerBuilder $container): void {
            $container->register('app.nameless', NamelessSloCommand::class)->addTag('console.command');
        });
    }

    public function testTagCommandAttributeNamesTheCommand(): void
    {
        $catalog = $this->catalog(static function (ContainerBuilder $container): void {
            $container->register('app.nameless', NamelessSloCommand::class)->addTag('console.command', ['command' => 'app:named']);
        });

        self::assertSame(['command:app:named'], $catalog->extras()->scheduledTasks);
    }

    public function testConsoleTagMethodsMakeOwnPointsDespiteADefaultMethodSchedulerTask(): void
    {
        $catalog = $this->catalog(static function (ContainerBuilder $container): void {
            $container->register('app.close_day', CloseDayCommand::class)
                ->addTag('console.command', ['method' => 'run', 'command' => 'x'])
                ->addTag('scheduler.task', ['frequency' => 60, 'trigger' => 'every'])
            ;
        });

        self::assertSame(['app.close_day::__invoke', 'command:x'], $catalog->extras()->scheduledTasks);
        self::assertSame(['scheduled_task:app.close_day::__invoke', 'scheduled_task:command:x'], $this->points($this->definition($catalog, 'day.close')));
        self::assertCount(1, $this->definition($catalog, 'day.close')->objectives());
    }

    public function testOnlyTheCommandOwnedByTheSchedulerIsSkipped(): void
    {
        $catalog = $this->catalog(static function (ContainerBuilder $container): void {
            $container->register('app.close_day', CloseDayCommand::class)
                ->addTag('console.command', ['method' => 'a', 'command' => 'x'])
                ->addTag('console.command', ['method' => 'b', 'command' => 'y'])
                ->addTag('scheduler.task', ['frequency' => 60, 'method' => 'a', 'trigger' => 'every'])
            ;
        });

        self::assertSame(['command:x', 'command:y'], $catalog->extras()->scheduledTasks);
        self::assertSame([], $catalog->conflicts());
        self::assertSame(['scheduled_task:command:x', 'scheduled_task:command:y'], $this->points($this->definition($catalog, 'day.close')));
        self::assertCount(1, $this->definition($catalog, 'day.close')->objectives());
    }

    /**
     * @param Closure(ContainerBuilder): void $configure
     */
    private function catalog(Closure $configure): CompiledSloCatalog
    {
        $catalog = TestContainer::compile([], $configure)->get(CompiledSloCatalog::class);
        self::assertInstanceOf(CompiledSloCatalog::class, $catalog);

        return $catalog;
    }

    /**
     * @param non-empty-string $name
     */
    private function definition(CompiledSloCatalog $catalog, string $name): SloDefinition
    {
        $definition = $catalog->get(SloName::fromString($name));
        self::assertInstanceOf(SloDefinition::class, $definition, $name . ' is defined');

        return $definition;
    }

    /**
     * @return list<non-empty-string>
     */
    private function points(SloDefinition $definition): array
    {
        return array_map(static fn (PointId $point): string => $point->toString(), $definition->points());
    }
}
