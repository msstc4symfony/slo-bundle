<?php

declare(strict_types=1);

namespace Msstc4Symfony\SloBundle\Application\Catalog;

use Msstc4Symfony\SloBundle\Application\Port\CatalogDiagnosticsInterface;
use Msstc4Symfony\SloBundle\Domain\Entity\SloDefinition;
use Msstc4Symfony\SloBundle\Domain\Enum\PointType;
use Msstc4Symfony\SloBundle\Domain\ValueObject\PointId;
use Msstc4Symfony\SloBundle\Domain\ValueObject\StoppedAfter;

/**
 * Effective stopped-after interval of one scheduled task: declared on the SLO, else derived from the point's schedule.
 *
 * @internal
 */
final readonly class StoppedAfterResolver
{
    public function __construct(private CatalogDiagnosticsInterface $diagnostics)
    {
    }

    public function resolve(SloDefinition $definition, PointId $point): ResolvedStoppedAfter
    {
        if ($definition->pointType() !== PointType::ScheduledTask) {
            return new ResolvedStoppedAfter(null, StoppedAfterSource::None);
        }
        $declared = $definition->stoppedAfter();
        if ($declared === false) {
            return new ResolvedStoppedAfter(null, StoppedAfterSource::Off);
        }
        if ($declared instanceof StoppedAfter) {
            return new ResolvedStoppedAfter($declared, StoppedAfterSource::Declared);
        }
        $minutes = $this->diagnostics->extras()->scheduledTaskIntervals[$point->id] ?? null;

        return $minutes === null
            ? new ResolvedStoppedAfter(null, StoppedAfterSource::None)
            : new ResolvedStoppedAfter(StoppedAfter::fromMinutes($minutes), StoppedAfterSource::Derived);
    }
}
