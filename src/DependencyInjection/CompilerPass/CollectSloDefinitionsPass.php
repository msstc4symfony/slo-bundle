<?php

declare(strict_types=1);

namespace Msstc4Symfony\SloBundle\DependencyInjection\CompilerPass;

use LogicException;
use Msstc4Symfony\SloBundle\Application\Discovery\CatalogAssembler;
use Msstc4Symfony\SloBundle\Application\Discovery\CatalogContents;
use Msstc4Symfony\SloBundle\Application\Discovery\CatalogExtras;
use Msstc4Symfony\SloBundle\Application\Discovery\DiscoveryErrors;
use Msstc4Symfony\SloBundle\Application\Discovery\ScheduledTaskPoint;
use Msstc4Symfony\SloBundle\DependencyInjection\CompilerPass\Discovery\AttributeReader;
use Msstc4Symfony\SloBundle\DependencyInjection\CompilerPass\Discovery\ConsoleCommandReader;
use Msstc4Symfony\SloBundle\DependencyInjection\CompilerPass\Discovery\ControllerReader;
use Msstc4Symfony\SloBundle\DependencyInjection\CompilerPass\Discovery\DefaultsReader;
use Msstc4Symfony\SloBundle\DependencyInjection\CompilerPass\Discovery\HandlerReader;
use Msstc4Symfony\SloBundle\DependencyInjection\CompilerPass\Discovery\MessengerRouting;
use Msstc4Symfony\SloBundle\DependencyInjection\CompilerPass\Discovery\MetricsParameters;
use Msstc4Symfony\SloBundle\DependencyInjection\CompilerPass\Discovery\OperationReader;
use Msstc4Symfony\SloBundle\DependencyInjection\CompilerPass\Discovery\ScheduledTaskReader;
use Msstc4Symfony\SloBundle\DependencyInjection\CompilerPass\Discovery\TaggedPointReader;
use Msstc4Symfony\SloBundle\Domain\ValueObject\PointId;
use Msstc4Symfony\SloBundle\Infrastructure\Catalog\CatalogDump;
use Msstc4Symfony\SloBundle\Infrastructure\Catalog\CompiledSloCatalog;
use Msstc4Symfony\SloBundle\Infrastructure\MetricsBundle\MetricsBundleSeriesCatalog;
use Msstc4Symfony\SloBundle\Infrastructure\RouteIndex\RouteIndexFile;
use Msstc4Symfony\SloBundle\Infrastructure\Scheduler\ScheduledTaskMessage;
use Override;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Builds the SLO catalog from controllers, Messenger handlers, tagged points, configured operations, Scheduler tasks and
 * console commands (spec 5.2).
 * Runs TYPE_BEFORE_OPTIMIZATION, priority -10: after attribute autoconfiguration has added the tags and after metric
 * enums appended at priority 0 by any bundle.
 *
 * @internal
 */
final class CollectSloDefinitionsPass implements CompilerPassInterface
{
    public const DEFAULT_WINDOW = '30d';

    private const PARAMETER_PREFIX = 'msstc4symfony_slo.';

    #[Override]
    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasDefinition(CompiledSloCatalog::class)) {
            return;
        }

        $errors = new DiscoveryErrors();
        $assembler = new CatalogAssembler();
        $attributes = new AttributeReader($assembler, $errors);

        $controllerReader = new ControllerReader($attributes);
        $controllers = $controllerReader->read($container);
        $failureTransports = MessengerRouting::failureTransports($container, $this->parameter($container, 'defaults.messenger.failure_transports'));
        $handlers = (new HandlerReader($attributes, $errors))->read($container, $failureTransports);
        $taggedPoints = (new TaggedPointReader($attributes, $errors))->read($container);
        $operations = (new OperationReader($assembler))->read($this->parameter($container, 'operations'));
        $scheduledTaskReader = new ScheduledTaskReader($attributes, $errors);
        $scheduledTasks = $scheduledTaskReader->read($container);
        $consoleCommands = (new ConsoleCommandReader($attributes, $errors))->read($container);
        $scheduledPoints = array_map(
            static fn (PointId $point): string => $point->id,
            [...$scheduledTasks->items, ...$consoleCommands->items, ...array_map(ScheduledTaskPoint::forMessage(...), $handlers->messageTasks)],
        );
        sort($scheduledPoints, SORT_STRING);

        $extras = new CatalogExtras(
            $controllers,
            $handlers->items,
            $taggedPoints->items,
            $operations,
            $failureTransports,
            MetricsParameters::buckets($container),
            MetricsParameters::httpIgnoredRoutes($container),
            [...$handlers->warnings, ...$taggedPoints->warnings],
            $controllerReader->serviceIds($container),
            scheduledTasks: $scheduledPoints,
        );
        $contents = $assembler->assemble(DefaultsReader::factory($container), $errors, $extras);

        if (!$errors->isEmpty()) {
            throw new InvalidConfigurationException($errors->summary());
        }

        // Derived after assembly: only points of an SLO without a declared stoppedAfter need an interval.
        $contents = new CatalogContents($contents->definitions, $contents->conflicts, $contents->ignored, $contents->extras->withScheduledTaskIntervals(
            $scheduledTaskReader->derivedIntervals($container, $contents->definitions, fn (string $message) => $container->log($this, $message)),
        ));

        // The message labels indexed here must be the ones the runtime SeriesCatalogInterface alias computes; the port is
        // @internal and aliased to MetricsBundleSeriesCatalog (pinned by CollectSloDefinitionsPassTest).
        $dump = self::escape(CatalogDump::toArray($contents, new MetricsBundleSeriesCatalog()));
        $container->getDefinition(CompiledSloCatalog::class)->setArgument('$catalog', $dump);
        if ($container->hasDefinition(ScheduledTaskMessage::class)) {
            $container->getDefinition(ScheduledTaskMessage::class)->setArgument('$messageClasses', $handlers->messageTasks);
        }
        if ($container->hasDefinition(RouteIndexFile::class)) {
            $container->getDefinition(RouteIndexFile::class)->setArgument('$fingerprint', $this->fingerprint($dump));
        }
    }

    /**
     * String values of a service argument are parameter-resolved ("%name%") and the dump holds user strings
     * (IgnoreMonitoring reasons, tag attributes): every "%" is doubled, the container turns "%%" back into "%".
     * Keys are not unescaped by ContainerBuilder, so a "%" in a key is rejected here for every reader at once.
     *
     * @param array<array-key, mixed> $value
     *
     * @return array<array-key, mixed>
     *
     * @throws LogicException when a key contains "%"
     */
    public static function escape(array $value): array
    {
        $escaped = [];
        foreach ($value as $key => $item) {
            if (\is_string($key) && str_contains($key, '%')) {
                throw new LogicException(\sprintf('The compiled SLO catalog cannot hold the key "%s": "%%" is not allowed in dumped keys.', $key));
            }
            $escaped[$key] = match (true) {
                \is_string($item) => str_replace('%', '%%', $item),
                \is_array($item) => self::escape($item),
                default => $item,
            };
        }

        return $escaped;
    }

    /**
     * @param array<array-key, mixed> $dump
     *
     * @return non-empty-string
     */
    private function fingerprint(array $dump): string
    {
        return hash('xxh128', serialize($dump));
    }

    private function parameter(ContainerBuilder $container, string $path): mixed
    {
        $name = self::PARAMETER_PREFIX . $path;

        return $container->hasParameter($name) ? $container->getParameterBag()->resolveValue($container->getParameter($name)) : null;
    }
}
