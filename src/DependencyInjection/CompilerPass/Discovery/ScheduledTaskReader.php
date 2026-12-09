<?php

declare(strict_types=1);

namespace Msstc4Symfony\SloBundle\DependencyInjection\CompilerPass\Discovery;

use Closure;
use Generator;
use Msstc4Symfony\SloBundle\Application\Discovery\DiscoveryErrors;
use Msstc4Symfony\SloBundle\Application\Discovery\ScheduledTaskPoint;
use Msstc4Symfony\SloBundle\Domain\ValueObject\PointId;
use Msstc4Symfony\SloBundle\Domain\ValueObject\StoppedAfter;
use ReflectionClass;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Scheduler\Messenger\ServiceCallMessage;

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
        foreach ($this->tasks($container) as [$point, , $id, $command, $method, $class]) {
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
            if (!$command && $class->hasMethod($method)) {
                $this->attributes->apply($point, $class->getMethod($method));
            }
        }
        ksort($points, SORT_STRING);

        return new ReadResult(array_values($points), []);
    }

    /**
     * The smallest interval among the tags of each point; a tag without one is logged unless it has an `until`.
     *
     * @param Closure(string): void $log
     *
     * @return array<non-empty-string, positive-int> point id => minutes, sorted by point id
     */
    public function derivedIntervals(ContainerBuilder $container, Closure $log): array
    {
        $minutes = [];
        foreach ($this->tasks($container) as [$point, $tag, $id, $command, $method]) {
            if (!$point instanceof PointId) {
                continue;
            }
            $interval = ScheduleInterval::of($tag, $command ? $this->commandContext($point, $tag) : $this->serviceContext($id, $method, $tag));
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
     * One entry per `scheduler.task` tag; the point is null for a command task whose name cannot be resolved.
     *
     * @return Generator<int, array{PointId|null, array<array-key, mixed>, non-empty-string, bool, non-empty-string, ReflectionClass<object>}, mixed, void>
     */
    private function tasks(ContainerBuilder $container): Generator
    {
        foreach ($container->findTaggedServiceIds(ScheduledTaskPoint::TAG) as $id => $tags) {
            $class = ServiceClass::reflect($container, $id);
            if (!$class instanceof ReflectionClass || $id === '') {
                continue;
            }
            foreach ($tags as $tag) {
                $method = CommandName::tagMethod($tag);
                $command = CommandName::isCommandTask($container, $id, $method);
                $point = $command ? $this->commandPoint($container, $id, $method) : ScheduledTaskPoint::forService($id, $method);
                yield [$point, \is_array($tag) ? $tag : [], $id, $command, $method, $class];
            }
        }
    }

    private function commandPoint(ContainerBuilder $container, string $id, string $method): ?PointId
    {
        $name = CommandName::resolve($container, $id, $method);

        return $name === null ? null : ScheduledTaskPoint::forCommand($name);
    }

    /**
     * The RunCommandMessage input AddScheduleMessengerPass builds for the task.
     *
     * @param array<array-key, mixed> $tag
     */
    private function commandContext(PointId $point, array $tag): string
    {
        $name = substr($point->id, \strlen(ScheduledTaskPoint::COMMAND_PREFIX));
        $arguments = $tag['arguments'] ?? '';
        $input = match (true) {
            \is_array($arguments) => (string) new ArrayInput(['command' => $name, ...$arguments]),
            \is_string($arguments) && $arguments !== '' => $name . ' ' . $arguments,
            default => $name,
        };

        return (string) new RunCommandMessage($input);
    }

    /**
     * @param array<array-key, mixed> $tag
     */
    private function serviceContext(string $id, string $method, array $tag): string
    {
        if (!class_exists(ServiceCallMessage::class)) {
            return '';
        }

        return (string) new ServiceCallMessage($id, $method, (array) ($tag['arguments'] ?? []));
    }

    private function scalar(mixed $value): string
    {
        return \is_scalar($value) ? (string) $value : '';
    }
}
