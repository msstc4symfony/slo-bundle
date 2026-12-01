<?php

declare(strict_types=1);

namespace Msstc4Symfony\SloBundle\DependencyInjection\CompilerPass\Discovery;

use Msstc4Symfony\SloBundle\Application\Discovery\DiscoveryErrors;
use Msstc4Symfony\SloBundle\Application\Discovery\ScheduledTaskPoint;
use Msstc4Symfony\SloBundle\Domain\ValueObject\PointId;
use ReflectionClass;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Console commands declaring #[Slo] / #[IgnoreMonitoring] on the class, from `console.command` tags. Commands that are
 * also Scheduler tasks are already points of ScheduledTaskReader and are skipped, otherwise #[Slo] would be declared twice.
 *
 * @internal
 */
final readonly class ConsoleCommandReader
{
    private const COMMAND_TAG = 'console.command';

    public function __construct(
        private AttributeReader $attributes,
        private DiscoveryErrors $errors,
    ) {
    }

    /**
     * @return ReadResult<PointId> points sorted by point
     */
    public function read(ContainerBuilder $container): ReadResult
    {
        $points = [];
        foreach ($container->findTaggedServiceIds(self::COMMAND_TAG) as $id => $tags) {
            $class = ServiceClass::reflect($container, $id);
            if (!$class instanceof ReflectionClass || $id === '' || !AttributeReader::declaresAny($class)) {
                continue;
            }
            $scheduled = $container->hasDefinition($id) && $container->getDefinition($id)->hasTag(ScheduledTaskPoint::TAG);
            foreach ($tags as $tag) {
                $method = $this->method($tag);
                if ($scheduled && CommandName::isCommandTask($container, $id, $method)) {
                    continue;
                }
                $name = CommandName::resolve($container, $id, $method);
                if ($name === null) {
                    $this->errors->add(\sprintf('service "%s": console command declares #[Slo] or #[IgnoreMonitoring] but cannot resolve the command name; set it with #[AsCommand] or the "command" attribute of the console.command tag.', $id));
                    continue;
                }
                $point = ScheduledTaskPoint::forCommand($name);
                if (isset($points[$point->toString()])) {
                    continue;
                }
                $points[$point->toString()] = $point;
                $this->attributes->apply($point, $class);
            }
        }
        ksort($points, SORT_STRING);

        return new ReadResult(array_values($points), []);
    }

    /**
     * @return non-empty-string
     */
    private function method(mixed $tag): string
    {
        $method = \is_array($tag) ? $tag['method'] ?? null : null;

        return \is_string($method) && $method !== '' ? $method : ScheduledTaskPoint::DEFAULT_METHOD;
    }
}
