<?php

declare(strict_types=1);

namespace Msstc4Symfony\SloBundle\Test\Unit\Infrastructure\Catalog;

use Closure;
use InvalidArgumentException;
use Msstc4Symfony\SloBundle\Application\Attribute\Availability;
use Msstc4Symfony\SloBundle\Application\Attribute\Combined;
use Msstc4Symfony\SloBundle\Application\Attribute\Latency;
use Msstc4Symfony\SloBundle\Application\Attribute\Slo;
use Msstc4Symfony\SloBundle\Application\Discovery\CatalogAssembler;
use Msstc4Symfony\SloBundle\Application\Discovery\CatalogExtras;
use Msstc4Symfony\SloBundle\Application\Discovery\DefinitionFactory;
use Msstc4Symfony\SloBundle\Application\Discovery\DiscoveryErrors;
use Msstc4Symfony\SloBundle\Application\Discovery\HandlerInfo;
use Msstc4Symfony\SloBundle\Application\Discovery\TaggedPoint;
use Msstc4Symfony\SloBundle\Domain\Enum\PointType;
use Msstc4Symfony\SloBundle\Domain\Enum\StrategyPreference;
use Msstc4Symfony\SloBundle\Domain\ValueObject\PointId;
use Msstc4Symfony\SloBundle\Domain\ValueObject\StoppedAfter;
use Msstc4Symfony\SloBundle\Infrastructure\Catalog\CatalogDump;
use Msstc4Symfony\SloBundle\Infrastructure\MetricsBundle\MetricsBundleSeriesCatalog;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;

final class CatalogDumpTest extends TestCase
{
    public function testRoundTripKeepsDefinitionsConflictsIgnoredAndExtras(): void
    {
        $assembler = new CatalogAssembler();
        $create = PointId::of(PointType::HttpRoute, 'App\Controller::create');
        $update = PointId::of(PointType::HttpRoute, 'App\Controller::update');
        $assembler->declare($create, new Slo('payment.create', [new Availability(99.95), new Latency('200ms', 99, true), new Combined('1.5s', 95)], window: '1mo', badStatuses: [429, '5xx'], ineligibleStatuses: ['400-404']));
        $assembler->declare($update, new Slo('payment.create', [new Availability(99.95), new Latency('200ms', 99, true), new Combined('1.5s', 95)], window: '1mo', badStatuses: ['5xx', 429], ineligibleStatuses: ['400-404']));
        $assembler->declare($create, new Slo('payment.conflict', [new Availability(99.9)]));
        $assembler->declare($update, new Slo('payment.conflict', [new Availability(99.5)]));
        $assembler->declare(PointId::of(PointType::ScheduledTask, 'App\Task\Cleanup::__invoke'), new Slo('cleanup.run', [new Availability(99)], deadline: '2m', stoppedAfter: '2h'));
        $assembler->declare(PointId::of(PointType::ScheduledTask, 'App\Task\Quiet::__invoke'), new Slo('quiet.run', [new Availability(99)], deadline: '1m', stoppedAfter: false));
        $assembler->declare(PointId::of(PointType::ScheduledTask, 'App\Task\Plain::__invoke'), new Slo('plain.run', [new Availability(99)], deadline: '1m'));
        $assembler->declare(PointId::of(PointType::MessengerMessage, 'App\Message\Pay'), new Slo('payment.process', [new Availability(99)], countAttempts: true, strategy: StrategyPreference::Dedicated));
        $assembler->ignore(PointId::of(PointType::HttpRoute, 'App\Controller::health'), 'probe');

        $extras = new CatalogExtras(
            [stdClass::class => ['create', 'update']],
            [new HandlerInfo(stdClass::class, 'App\Message\Pay', true, 'async')],
            [new TaggedPoint(PointId::of(PointType::LogicAction, 'refund'), 'RefundAction'), new TaggedPoint(PointId::of(PointType::LogicAction, 'cleanup'), null)],
            ['payment.validation'],
            ['failed'],
            ['request_duration_histogram_seconds' => [0.1, 1.0]],
            ['health'],
            ['a warning'],
            scheduledTasks: ['App\Task\Cleanup::__invoke', 'command:app:sync'],
            scheduledTaskIntervals: ['App\Task\Cleanup::__invoke' => 90, 'command:app:sync' => 1800],
        );
        $errors = new DiscoveryErrors();
        $contents = $assembler->assemble(new DefinitionFactory('30d', ['5xx'], [], true, false), $errors, $extras);
        self::assertTrue($errors->isEmpty(), $errors->summary());

        $dump = CatalogDump::toArray($contents, new MetricsBundleSeriesCatalog());
        $restored = CatalogDump::fromArray($dump);

        self::assertEquals($contents, $restored);
        self::assertSame($dump, CatalogDump::toArray($restored, new MetricsBundleSeriesCatalog()));
        self::assertSame(['cleanup.run', 'payment.create', 'payment.process', 'plain.run', 'quiet.run'], array_column($dump['definitions'], 'name'));
        self::assertSame([120_000, null, null, 60_000, 60_000], array_column($dump['definitions'], 'deadline_ms'));
        self::assertSame([120, null, null, null, false], array_column($dump['definitions'], 'stopped_after_minutes'));
        self::assertEquals(StoppedAfter::fromMinutes(120), $restored->definitions[0]->stoppedAfter());
        self::assertNull($restored->definitions[3]->stoppedAfter());
        self::assertFalse($restored->definitions[4]->stoppedAfter());
        self::assertSame(120_000, $restored->definitions[0]->deadline()?->milliseconds);
        self::assertSame(['App\Controller::create', 'App\Controller::update'], array_map(static fn (PointId $p): string => $p->id, $restored->definitions[1]->points()));
        self::assertSame(['payment.conflict'], array_keys($restored->conflicts));
        self::assertSame($update->toString(), $restored->conflicts['payment.conflict'][1]->point->toString());
        self::assertSame(['http_route:App\Controller::health' => 'probe'], $restored->ignored);
        self::assertTrue($restored->extras->hasHttpPoints);
        self::assertSame(['App\Task\Cleanup::__invoke', 'command:app:sync'], $restored->extras->scheduledTasks);
        self::assertSame(['App\Task\Cleanup::__invoke' => 90, 'command:app:sync' => 1800], $dump['extras']['scheduled_task_intervals']);
        self::assertSame(['App\Task\Cleanup::__invoke' => 90, 'command:app:sync' => 1800], $restored->extras->scheduledTaskIntervals);
    }

    /**
     * @return iterable<string, array{Closure(CatalogAssembler): void, bool}>
     */
    public static function httpPointsProvider(): iterable
    {
        yield 'none' => [static function (): void {
        }, false];
        yield 'operation and message only' => [static function (CatalogAssembler $assembler): void {
            $assembler->declare(PointId::of(PointType::Operation, 'export'), new Slo('export', [new Availability(99)]));
            $assembler->declare(PointId::of(PointType::MessengerMessage, 'App\Pay'), new Slo('pay', [new Availability(99)]));
        }, false];
        yield 'ignored route only' => [static function (CatalogAssembler $assembler): void {
            $assembler->ignore(PointId::of(PointType::HttpRoute, 'A::health'), 'probe');
        }, false];
        yield 'http definition' => [static function (CatalogAssembler $assembler): void {
            $assembler->declare(PointId::of(PointType::HttpRoute, 'A::b'), new Slo('a.b', [new Availability(99)]));
        }, true];
        yield 'http conflict only' => [static function (CatalogAssembler $assembler): void {
            $assembler->declare(PointId::of(PointType::HttpRoute, 'A::b'), new Slo('dup', [new Availability(99)]));
            $assembler->declare(PointId::of(PointType::HttpRoute, 'A::c'), new Slo('dup', [new Availability(98)]));
        }, true];
    }

    /**
     * @param Closure(CatalogAssembler): void $declare
     */
    #[DataProvider('httpPointsProvider')]
    public function testAssemblerFlagsCatalogsWithHttpPoints(Closure $declare, bool $expected): void
    {
        $assembler = new CatalogAssembler();
        $declare($assembler);
        $contents = $assembler->assemble(new DefinitionFactory('30d', ['5xx'], [], true, false), new DiscoveryErrors(), new CatalogExtras(hasHttpPoints: !$expected));

        self::assertSame($expected, $contents->extras->hasHttpPoints);
        self::assertSame($expected, CatalogDump::toArray($contents, new MetricsBundleSeriesCatalog())['extras']['has_http_points']);
    }

    public function testPointIdMayContainColons(): void
    {
        self::assertSame('App\X::run', CatalogDump::point('http_route:App\X::run')->id);
    }

    public function testLargestThresholdSurvivesTheDump(): void
    {
        $assembler = new CatalogAssembler();
        $assembler->declare(PointId::of(PointType::HttpRoute, 'App\Controller::slow'), new Slo('report.export', [new Latency('999999.999s', 99)]));

        $errors = new DiscoveryErrors();
        $contents = $assembler->assemble(new DefinitionFactory('30d', ['5xx'], [], true, false), $errors, new CatalogExtras());
        self::assertTrue($errors->isEmpty(), $errors->summary());

        self::assertEquals($contents, CatalogDump::fromArray(CatalogDump::toArray($contents, new MetricsBundleSeriesCatalog())));
    }

    public function testInvalidPointIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        CatalogDump::point('http_route');
    }

    public function testDumpedDefinitionGoesThroughTheEntityInvariants(): void
    {
        $this->expectExceptionObject(new InvalidArgumentException('SLO "payment.validation": badStatuses must keep the default on operation points.'));

        CatalogDump::definition([
            'name' => 'payment.validation',
            'point_type' => 'operation',
            'points' => ['operation:payment.validation'],
            'objectives' => [['kind' => 'availability', 'target' => 99.0, 'threshold_ms' => null, 'include_errors' => false]],
            'window' => '30d',
            'bad_statuses' => ['4xx'],
            'ineligible_statuses' => [],
            'expected_failure_is_good' => true,
            'count_attempts' => false,
            'strategy' => 'dedicated',
            'deadline_ms' => null,
            'stopped_after_minutes' => null,
        ]);
    }
}
