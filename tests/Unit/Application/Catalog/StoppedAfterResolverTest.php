<?php

declare(strict_types=1);

namespace Msstc4Symfony\SloBundle\Test\Unit\Application\Catalog;

use Msstc4Symfony\SloBundle\Application\Attribute\Availability;
use Msstc4Symfony\SloBundle\Application\Attribute\Slo;
use Msstc4Symfony\SloBundle\Application\Catalog\StoppedAfterResolver;
use Msstc4Symfony\SloBundle\Application\Catalog\StoppedAfterSource;
use Msstc4Symfony\SloBundle\Application\Discovery\CatalogExtras;
use Msstc4Symfony\SloBundle\Domain\Entity\SloDefinition;
use Msstc4Symfony\SloBundle\Domain\Enum\PointType;
use Msstc4Symfony\SloBundle\Domain\ValueObject\PointId;
use Msstc4Symfony\SloBundle\Domain\ValueObject\SloName;
use PHPUnit\Framework\TestCase;

final class StoppedAfterResolverTest extends TestCase
{
    private const TASK = 'App\\Cleanup::__invoke';

    public function testANonTaskDefinitionHasNone(): void
    {
        $point = PointId::of(PointType::HttpRoute, 'A::create');
        [$resolver, $definition] = $this->resolverFor($point, new Slo('a.create', [new Availability(99)]), [self::TASK => 90]);

        $resolved = $resolver->resolve($definition, $point);

        self::assertSame(StoppedAfterSource::None, $resolved->source);
        self::assertNull($resolved->value);
    }

    public function testSwitchedOffIsOffEvenWithADerivedInterval(): void
    {
        $point = $this->task();
        [$resolver, $definition] = $this->resolverFor($point, new Slo('cleanup.run', [new Availability(99)], deadline: '5m', stoppedAfter: false), [self::TASK => 90]);

        $resolved = $resolver->resolve($definition, $point);

        self::assertSame(StoppedAfterSource::Off, $resolved->source);
        self::assertNull($resolved->value);
    }

    public function testADeclaredValueWinsOverTheDerivedOne(): void
    {
        $point = $this->task();
        [$resolver, $definition] = $this->resolverFor($point, new Slo('cleanup.run', [new Availability(99)], deadline: '5m', stoppedAfter: '25h'), [self::TASK => 90]);

        $resolved = $resolver->resolve($definition, $point);

        self::assertSame(StoppedAfterSource::Declared, $resolved->source);
        self::assertSame('25h', $resolved->value?->toString());
    }

    public function testWithoutADeclaredValueTheDerivedIntervalOfThePointApplies(): void
    {
        $point = $this->task();
        [$resolver, $definition] = $this->resolverFor($point, new Slo('cleanup.run', [new Availability(99)], deadline: '5m'), [self::TASK => 90, 'App\\Other::__invoke' => 5]);

        $resolved = $resolver->resolve($definition, $point);

        self::assertSame(StoppedAfterSource::Derived, $resolved->source);
        self::assertSame('90m', $resolved->value?->toString());
    }

    public function testWithoutADeclaredOrDerivedIntervalThereIsNone(): void
    {
        $point = $this->task();
        [$resolver, $definition] = $this->resolverFor($point, new Slo('cleanup.run', [new Availability(99)], deadline: '5m'), ['App\\Other::__invoke' => 5]);

        $resolved = $resolver->resolve($definition, $point);

        self::assertSame(StoppedAfterSource::None, $resolved->source);
        self::assertNull($resolved->value);
    }

    /**
     * @param array<non-empty-string, positive-int> $intervals
     *
     * @return array{StoppedAfterResolver, SloDefinition}
     */
    private function resolverFor(PointId $point, Slo $slo, array $intervals): array
    {
        $catalog = CatalogFixture::build(static function ($assembler) use ($point, $slo): void {
            $assembler->declare($point, $slo);
        }, new CatalogExtras(scheduledTaskIntervals: $intervals));
        $definition = $catalog->get(SloName::fromString($slo->name));
        self::assertInstanceOf(SloDefinition::class, $definition);

        return [new StoppedAfterResolver($catalog), $definition];
    }

    private function task(): PointId
    {
        return PointId::of(PointType::ScheduledTask, self::TASK);
    }
}
