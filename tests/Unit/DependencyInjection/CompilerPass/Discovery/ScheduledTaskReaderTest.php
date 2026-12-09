<?php

declare(strict_types=1);

namespace Msstc4Symfony\SloBundle\Test\Unit\DependencyInjection\CompilerPass\Discovery;

use Msstc4Symfony\SloBundle\Application\Attribute\Availability;
use Msstc4Symfony\SloBundle\Application\Attribute\Slo;
use Msstc4Symfony\SloBundle\Application\Discovery\CatalogAssembler;
use Msstc4Symfony\SloBundle\Application\Discovery\DiscoveryErrors;
use Msstc4Symfony\SloBundle\DependencyInjection\CompilerPass\Discovery\AttributeReader;
use Msstc4Symfony\SloBundle\DependencyInjection\CompilerPass\Discovery\ScheduledTaskReader;
use Msstc4Symfony\SloBundle\Domain\Enum\PointType;
use Msstc4Symfony\SloBundle\Domain\ValueObject\PointId;
use Msstc4Symfony\SloBundle\Test\Fixtures\Scheduler\CleanupTask;
use Msstc4Symfony\SloBundle\Test\Unit\Application\Catalog\CatalogFixture;
use PHPUnit\Framework\Attributes\RequiresMethod;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Scheduler\RecurringMessage;

final class ScheduledTaskReaderTest extends TestCase
{
    #[RequiresMethod(RecurringMessage::class, 'every')]
    public function testAPointHoldingAPercentSignGetsNoIntervalAndIsLogged(): void
    {
        $container = new ContainerBuilder();
        $container->register('app.cleanup', CleanupTask::class)
            ->addTag('scheduler.task', ['frequency' => 60, 'method' => 'run%daily', 'trigger' => 'every'])
            ->addTag('scheduler.task', ['frequency' => 60, 'method' => 'hourly', 'trigger' => 'every'])
        ;
        $definitions = CatalogFixture::build(static function (CatalogAssembler $assembler): void {
            $assembler->declare(PointId::of(PointType::ScheduledTask, 'app.cleanup::run%daily'), new Slo('cleanup.daily', [new Availability(99)], deadline: '5m'));
            $assembler->declare(PointId::of(PointType::ScheduledTask, 'app.cleanup::hourly'), new Slo('cleanup.hourly', [new Availability(99)], deadline: '5m'));
        })->all();
        $errors = new DiscoveryErrors();
        $log = [];

        $intervals = (new ScheduledTaskReader(new AttributeReader(new CatalogAssembler(), $errors), $errors))
            ->derivedIntervals($container, $definitions, static function (string $message) use (&$log): void {
                $log[] = $message;
            })
        ;

        self::assertSame(['app.cleanup::hourly' => 6], $intervals);
        self::assertSame(['slo: no stopped-after interval derived for scheduled task "app.cleanup::run%daily": "%" is not allowed in a compiled catalog key'], $log);
    }
}
