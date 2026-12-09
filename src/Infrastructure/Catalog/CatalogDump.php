<?php

declare(strict_types=1);

namespace Msstc4Symfony\SloBundle\Infrastructure\Catalog;

use InvalidArgumentException;
use Msstc4Symfony\SloBundle\Application\Discovery\CatalogContents;
use Msstc4Symfony\SloBundle\Application\Discovery\CatalogExtras;
use Msstc4Symfony\SloBundle\Application\Discovery\HandlerInfo;
use Msstc4Symfony\SloBundle\Application\Discovery\SloDeclaration;
use Msstc4Symfony\SloBundle\Application\Discovery\TaggedPoint;
use Msstc4Symfony\SloBundle\Application\Port\SeriesCatalogInterface;
use Msstc4Symfony\SloBundle\Domain\Entity\SloDefinition;
use Msstc4Symfony\SloBundle\Domain\Enum\ObjectiveKind;
use Msstc4Symfony\SloBundle\Domain\Enum\PointType;
use Msstc4Symfony\SloBundle\Domain\Enum\StrategyPreference;
use Msstc4Symfony\SloBundle\Domain\ValueObject\Classification;
use Msstc4Symfony\SloBundle\Domain\ValueObject\Deadline;
use Msstc4Symfony\SloBundle\Domain\ValueObject\LatencyThreshold;
use Msstc4Symfony\SloBundle\Domain\ValueObject\Objective;
use Msstc4Symfony\SloBundle\Domain\ValueObject\PointId;
use Msstc4Symfony\SloBundle\Domain\ValueObject\SloName;
use Msstc4Symfony\SloBundle\Domain\ValueObject\StatusSet;
use Msstc4Symfony\SloBundle\Domain\ValueObject\StoppedAfter;
use Msstc4Symfony\SloBundle\Domain\ValueObject\Target;
use Msstc4Symfony\SloBundle\Domain\ValueObject\Window;

/**
 * Plain-array form of the compiled catalog: the container dumps it as a service argument, so it holds scalars only.
 * point_index, conflicted_points, metric_labels and message_classes_by_label are lookup indexes for the request path
 * (derived from the other sections, never hydrated).
 *
 * @phpstan-type ObjectiveShape array{kind: value-of<ObjectiveKind>, target: float, threshold_ms: positive-int|null, include_errors: bool}
 * @phpstan-type DefinitionShape array{
 *     name: non-empty-string,
 *     point_type: value-of<PointType>,
 *     points: non-empty-list<non-empty-string>,
 *     objectives: non-empty-list<ObjectiveShape>,
 *     window: non-empty-string,
 *     bad_statuses: list<string>,
 *     ineligible_statuses: list<string>,
 *     expected_failure_is_good: bool,
 *     count_attempts: bool,
 *     strategy: value-of<StrategyPreference>,
 *     deadline_ms: positive-int|null,
 *     stopped_after_minutes: positive-int|false|null,
 * }
 * @phpstan-type HandlerShape array{handler_class: class-string, message_class: non-empty-string, async: bool, from_transport: non-empty-string|null, method: non-empty-string}
 * @phpstan-type TaggedPointShape array{point: non-empty-string, metric_label: non-empty-string|null}
 * @phpstan-type ExtrasShape array{
 *     controllers: array<class-string, list<non-empty-string>>,
 *     handlers: list<HandlerShape>,
 *     tagged_points: list<TaggedPointShape>,
 *     operations: list<non-empty-string>,
 *     failure_transports: list<non-empty-string>,
 *     metric_buckets: array<non-empty-string, list<float>>,
 *     http_ignored_routes: list<string>,
 *     warnings: list<non-empty-string>,
 *     controller_services: array<non-empty-string, class-string>,
 *     has_http_points: bool,
 *     scheduled_tasks: list<non-empty-string>,
 *     scheduled_task_intervals: array<non-empty-string, positive-int>,
 * }
 * @phpstan-type CatalogShape array{
 *     format: positive-int,
 *     definitions: list<DefinitionShape>,
 *     conflicts: array<non-empty-string, non-empty-list<DefinitionShape>>,
 *     ignored: array<non-empty-string, non-empty-string>,
 *     extras: ExtrasShape,
 *     point_index: array<non-empty-string, non-empty-list<non-negative-int>>,
 *     conflicted_points: array<non-empty-string, non-empty-list<non-empty-string>>,
 *     metric_labels: array<non-empty-string, non-empty-string>,
 *     message_classes_by_label: array<non-empty-string, non-empty-list<non-empty-string>>,
 * }
 *
 * @internal
 */
final class CatalogDump
{
    /** Bumped whenever CatalogShape changes, so a dump left in a stale cache is detected instead of misread. */
    public const FORMAT = 5;

    /**
     * @param SeriesCatalogInterface $series names the `message` label value of each handled message class
     *
     * @return CatalogShape
     */
    public static function toArray(CatalogContents $contents, SeriesCatalogInterface $series): array
    {
        $extras = $contents->extras;

        $pointIndex = [];
        foreach ($contents->definitions as $index => $definition) {
            foreach ($definition->points() as $point) {
                $pointIndex[$point->toString()][] = $index;
            }
        }
        ksort($pointIndex, SORT_STRING);
        $conflictedPoints = [];
        foreach ($contents->conflicts as $name => $declarations) {
            foreach ($declarations as $declaration) {
                $conflictedPoints[$declaration->point->toString()][$name] = $name;
            }
        }
        ksort($conflictedPoints, SORT_STRING);

        return [
            'format' => self::FORMAT,
            'definitions' => array_map(self::definitionToArray(...), $contents->definitions),
            'conflicts' => array_map(
                static fn (array $declarations): array => array_map(static fn (SloDeclaration $d): array => self::definitionToArray($d->definition), $declarations),
                $contents->conflicts,
            ),
            'ignored' => $contents->ignored,
            'extras' => [
                'controllers' => $extras->controllers,
                'handlers' => array_map(static fn (HandlerInfo $h): array => [
                    'handler_class' => $h->handlerClass,
                    'message_class' => $h->messageClass,
                    'async' => $h->async,
                    'from_transport' => $h->fromTransport,
                    'method' => $h->method,
                ], $extras->handlers),
                'tagged_points' => array_map(static fn (TaggedPoint $t): array => [
                    'point' => $t->point->toString(),
                    'metric_label' => $t->metricLabel,
                ], $extras->taggedPoints),
                'operations' => $extras->operations,
                'failure_transports' => $extras->failureTransports,
                'metric_buckets' => $extras->metricBuckets,
                'http_ignored_routes' => $extras->httpIgnoredRoutes,
                'warnings' => $extras->warnings,
                'controller_services' => $extras->controllerServices,
                'has_http_points' => $extras->hasHttpPoints,
                'scheduled_tasks' => $extras->scheduledTasks,
                'scheduled_task_intervals' => $extras->scheduledTaskIntervals,
            ],
            'point_index' => $pointIndex,
            'conflicted_points' => array_map(array_values(...), $conflictedPoints),
            'metric_labels' => self::metricLabels($extras),
            'message_classes_by_label' => self::messageClassesByLabel($extras, $series),
        ];
    }

    /**
     * @param CatalogShape $catalog
     */
    public static function fromArray(array $catalog): CatalogContents
    {
        if ($catalog['format'] !== self::FORMAT) {
            throw new InvalidArgumentException(\sprintf('Unsupported SLO catalog dump format %d, expected %d.', $catalog['format'], self::FORMAT));
        }

        return new CatalogContents(
            array_map(self::definition(...), $catalog['definitions']),
            array_map(
                static fn (array $declarations): array => array_map(static function (array $shape): SloDeclaration {
                    $definition = self::definition($shape);

                    return new SloDeclaration($definition->points()[0], $definition);
                }, $declarations),
                $catalog['conflicts'],
            ),
            $catalog['ignored'],
            self::extrasFromArray($catalog['extras']),
        );
    }

    /**
     * @param ExtrasShape $extras
     */
    public static function extrasFromArray(array $extras): CatalogExtras
    {
        return new CatalogExtras(
            $extras['controllers'],
            array_map(static fn (array $h): HandlerInfo => new HandlerInfo($h['handler_class'], $h['message_class'], $h['async'], $h['from_transport'], $h['method']), $extras['handlers']),
            array_map(static fn (array $t): TaggedPoint => new TaggedPoint(self::point($t['point']), $t['metric_label']), $extras['tagged_points']),
            $extras['operations'],
            $extras['failure_transports'],
            $extras['metric_buckets'],
            $extras['http_ignored_routes'],
            $extras['warnings'],
            $extras['controller_services'],
            $extras['has_http_points'],
            $extras['scheduled_tasks'],
            $extras['scheduled_task_intervals'],
        );
    }

    /**
     * @param non-empty-string $point as produced by PointId::toString()
     */
    public static function point(string $point): PointId
    {
        [$type, $id] = explode(':', $point, 2) + [1 => ''];
        if ($id === '') {
            throw new InvalidArgumentException(\sprintf('Invalid point "%s": expected <type>:<id>.', $point));
        }

        return PointId::of(PointType::from($type), $id);
    }

    /**
     * @param DefinitionShape $shape
     */
    public static function definition(array $shape): SloDefinition
    {
        return new SloDefinition(
            SloName::fromString($shape['name']),
            PointType::from($shape['point_type']),
            array_map(self::point(...), $shape['points']),
            array_map(self::objectiveFromArray(...), $shape['objectives']),
            Window::fromString($shape['window']),
            new Classification(
                StatusSet::fromList($shape['bad_statuses']),
                StatusSet::fromList($shape['ineligible_statuses']),
                $shape['expected_failure_is_good'],
                $shape['count_attempts'],
            ),
            StrategyPreference::from($shape['strategy']),
            $shape['deadline_ms'] === null ? null : Deadline::fromMilliseconds($shape['deadline_ms']),
            \is_int($shape['stopped_after_minutes']) ? StoppedAfter::fromMinutes($shape['stopped_after_minutes']) : $shape['stopped_after_minutes'],
        );
    }

    /**
     * @return DefinitionShape
     */
    private static function definitionToArray(SloDefinition $definition): array
    {
        $classification = $definition->classification();
        $stoppedAfter = $definition->stoppedAfter();

        return [
            'name' => $definition->name()->value,
            'point_type' => $definition->pointType()->value,
            'points' => array_map(static fn (PointId $p): string => $p->toString(), $definition->points()),
            'objectives' => array_map(static fn (Objective $o): array => [
                'kind' => $o->kind->value,
                'target' => $o->target->percent,
                'threshold_ms' => $o->threshold?->milliseconds,
                'include_errors' => $o->includeErrors,
            ], $definition->objectives()),
            'window' => $definition->window()->toString(),
            'bad_statuses' => $classification->badStatuses->canonical(),
            'ineligible_statuses' => $classification->ineligibleStatuses->canonical(),
            'expected_failure_is_good' => $classification->expectedFailureIsGood,
            'count_attempts' => $classification->countAttempts,
            'strategy' => $definition->strategyPreference()->value,
            'deadline_ms' => $definition->deadline()?->milliseconds,
            'stopped_after_minutes' => $stoppedAfter instanceof StoppedAfter ? $stoppedAfter->minutes : $stoppedAfter,
        ];
    }

    /**
     * @return array<non-empty-string, non-empty-string> tagged point => its `metric_label`
     */
    private static function metricLabels(CatalogExtras $extras): array
    {
        $labels = [];
        foreach ($extras->taggedPoints as $tagged) {
            if ($tagged->metricLabel !== null) {
                $labels[$tagged->point->toString()] = $tagged->metricLabel;
            }
        }
        ksort($labels, SORT_STRING);

        return $labels;
    }

    /**
     * @return array<non-empty-string, non-empty-list<non-empty-string>> `message` label value => handled message classes, sorted
     */
    private static function messageClassesByLabel(CatalogExtras $extras, SeriesCatalogInterface $series): array
    {
        $classes = [];
        foreach ($extras->handlers as $handler) {
            $classes[$series->messageLabel($handler->messageClass)][$handler->messageClass] = $handler->messageClass;
        }
        ksort($classes, SORT_STRING);

        return array_map(static function (array $byClass): array {
            ksort($byClass, SORT_STRING);

            return array_values($byClass);
        }, $classes);
    }

    /**
     * @param ObjectiveShape $shape
     */
    private static function objectiveFromArray(array $shape): Objective
    {
        $target = Target::fromPercent($shape['target']);
        $threshold = $shape['threshold_ms'] === null ? null : LatencyThreshold::fromMilliseconds($shape['threshold_ms']);

        return match (ObjectiveKind::from($shape['kind'])) {
            ObjectiveKind::Availability => Objective::availability($target),
            ObjectiveKind::Latency => Objective::latency($threshold ?? throw new InvalidArgumentException('Latency objective without threshold.'), $target, $shape['include_errors']),
            ObjectiveKind::Combined => Objective::combined($threshold ?? throw new InvalidArgumentException('Combined objective without threshold.'), $target),
        };
    }
}
