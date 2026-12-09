<?php

declare(strict_types=1);

namespace Msstc4Symfony\SloBundle\DependencyInjection\CompilerPass\Discovery;

use Closure;
use Generator;
use Msstc4Symfony\SloBundle\Application\Discovery\DiscoveryErrors;
use Msstc4Symfony\SloBundle\Application\Discovery\ScheduledTaskPoint;
use Msstc4Symfony\SloBundle\Domain\Entity\SloDefinition;
use Msstc4Symfony\SloBundle\Domain\Enum\PointType;
use Msstc4Symfony\SloBundle\Domain\ValueObject\PointId;
use Msstc4Symfony\SloBundle\Domain\ValueObject\StoppedAfter;
use ReflectionClass;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Symfony Scheduler tasks from `scheduler.task` tags (#[AsCronTask] / #[AsPeriodicTask] autoconfiguration). Without
 * symfony/scheduler nothing carries the tag and nothing is discovered.
 *
 * @internal
 */
final readonly class ScheduledTaskReader
{
    public function __construct(
        private AttributeReader $attributes,
        private DiscoveryErrors $errors,
    ) {
    }

    /**
     * Repeatable task attributes give one tag per schedule; they share one point, so its #[Slo] is declared once.
     *
     * @return ReadResult<PointId> points sorted by point
     */
    public function read(ContainerBuilder $container): ReadResult
    {
        $points = [];
        foreach (self::tasks($container) as [$point, , $id, $commandName, $method, $class]) {
            if (!$point instanceof PointId) {
                if (AttributeReader::declaresAny($class)) {
                    $this->errors->add(\sprintf('service "%s": scheduled command task declares #[Slo] or #[IgnoreMonitoring] but cannot resolve the command name; set it with #[AsCommand] or the "command" attribute of the console.command tag.', $id));
                }
                continue;
            }
            if (isset($points[$point->toString()])) {
                continue;
            }
            $points[$point->toString()] = $point;
            $this->attributes->apply($point, $class);
            // Command tasks read #[Slo] from the class only; a missing method fails in Symfony at run time.
            if ($commandName === null && $class->hasMethod($method)) {
                $this->attributes->apply($point, $class->getMethod($method));
            }
        }
        ksort($points, SORT_STRING);

        return new ReadResult(array_values($points), []);
    }

    /**
     * The smallest interval among the tags of each point that needs one: a point of a scheduled-task SLO that declares no
     * stoppedAfter. A tag without an interval is logged unless it has an `until`.
     *
     * @param list<SloDefinition> $definitions
     * @param Closure(string): void $log
     *
     * @return array<non-empty-string, positive-int> point id => minutes, sorted by point id
     */
    public function derivedIntervals(ContainerBuilder $container, array $definitions, Closure $log): array
    {
        $wanted = $this->pointsWithoutDeclaredInterval($definitions);
        $minutes = [];
        foreach (self::tasks($container) as [$point, $tag, $id, $commandName, $method]) {
            if (!$point instanceof PointId || !isset($wanted[$point->id])) {
                continue;
            }
            // ContainerBuilder does not unescape "%" in the keys of a service argument.
            if (str_contains($point->id, '%')) {
                $log(\sprintf('slo: no stopped-after interval derived for scheduled task "%s": "%%" is not allowed in a compiled catalog key', $point->id));

                continue;
            }
            $interval = ScheduleInterval::of($tag, self::context($commandName, $id, $method, $tag));
            if ($interval instanceof StoppedAfter) {
                $minutes[$point->id] = min($minutes[$point->id] ?? $interval->minutes, $interval->minutes);
            } elseif (($tag['until'] ?? null) === null) {
                $log(\sprintf('slo: no stopped-after interval derived for scheduled task "%s" (%s "%s")', $point->id, $this->scalar($tag['trigger'] ?? null), $this->scalar($tag['expression'] ?? $tag['frequency'] ?? null)));
            }
        }
        ksort($minutes, SORT_STRING);

        return $minutes;
    }

    /**
     * The message context of every `scheduler.task` tag with the tag itself, as derivedIntervals() hashes it.
     *
     * @internal
     *
     * @return list<array{array<array-key, mixed>, string}>
     */
    public static function tagContexts(ContainerBuilder $container): array
    {
        $contexts = [];
        foreach (self::tasks($container) as [, $tag, $id, $commandName, $method]) {
            $contexts[] = [$tag, self::context($commandName, $id, $method, $tag)];
        }

        return $contexts;
    }

    /**
     * @param non-empty-string|null $commandName
     * @param array<array-key, mixed> $tag
     */
    private static function context(?string $commandName, string $id, string $method, array $tag): string
    {
        return TaskMessageContext::of($commandName, $id, $method, $tag);
    }

    /**
     * @param list<SloDefinition> $definitions
     *
     * @return array<string, true>
     */
    private function pointsWithoutDeclaredInterval(array $definitions): array
    {
        $points = [];
        foreach ($definitions as $definition) {
            if ($definition->pointType() === PointType::ScheduledTask && $definition->stoppedAfter() === null) {
                foreach ($definition->points() as $point) {
                    $points[$point->id] = true;
                }
            }
        }

        return $points;
    }

    /**
     * One entry per `scheduler.task` tag with the command name of a command task; the point is null for a command task
     * whose name cannot be resolved.
     *
     * @return Generator<int, array{PointId|null, array<array-key, mixed>, non-empty-string, non-empty-string|null, non-empty-string, ReflectionClass<object>}, mixed, void>
     */
    private static function tasks(ContainerBuilder $container): Generator
    {
        foreach ($container->findTaggedServiceIds(ScheduledTaskPoint::TAG) as $id => $tags) {
            $class = ServiceClass::reflect($container, $id);
            if (!$class instanceof ReflectionClass || $id === '') {
                continue;
            }
            foreach ($tags as $tag) {
                $method = CommandName::tagMethod($tag);
                if (CommandName::isCommandTask($container, $id, $method)) {
                    $name = CommandName::resolve($container, $id, $method);
                    yield [$name === null ? null : ScheduledTaskPoint::forCommand($name), \is_array($tag) ? $tag : [], $id, $name, $method, $class];

                    continue;
                }
                yield [ScheduledTaskPoint::forService($id, $method), \is_array($tag) ? $tag : [], $id, null, $method, $class];
            }
        }
    }

    private function scalar(mixed $value): string
    {
        return \is_scalar($value) ? (string) $value : '';
    }
}
