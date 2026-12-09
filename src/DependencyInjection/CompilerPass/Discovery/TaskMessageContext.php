<?php

declare(strict_types=1);

namespace Msstc4Symfony\SloBundle\DependencyInjection\CompilerPass\Discovery;

use Stringable;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\Scheduler\DependencyInjection\AddScheduleMessengerPass;
use Throwable;

/**
 * The string of the message AddScheduleMessengerPass builds for one `scheduler.task` tag: RecurringMessage::cron()
 * hashes a hashed expression with it. The installed pass itself builds the message, because its rules (command name,
 * array arguments, transports) differ between Symfony releases: 7.4.0 turns array arguments into "Array".
 *
 * @internal
 */
final class TaskMessageContext
{
    private const TAG = 'scheduler.task';

    private const SCHEDULE = 'slo_context';

    private function __construct()
    {
    }

    /**
     * Never throws: null when symfony/scheduler is absent or its pass rejects the tag.
     *
     * @param array<array-key, mixed> $tag
     */
    public static function of(ContainerBuilder $container, string $serviceId, array $tag): ?string
    {
        if (!class_exists(AddScheduleMessengerPass::class) || !$container->hasDefinition($serviceId)) {
            return null;
        }

        // The pass may warn or deprecate (7.4.0 casts array arguments to string); the real pass reports the same.
        set_error_handler(static fn (): bool => true);
        try {
            $scratch = new ContainerBuilder($container->getParameterBag());
            $scratch->setResourceTracking(false);
            $definition = clone $container->getDefinition($serviceId);
            $definition->clearTag(self::TAG)->addTag(self::TAG, array_merge($tag, ['schedule' => self::SCHEDULE]));
            $scratch->setDefinition($serviceId, $definition);
            (new AddScheduleMessengerPass())->process($scratch);

            $call = $scratch->getDefinition('scheduler.provider.' . self::SCHEDULE)->getMethodCalls()[0] ?? null;
            $task = \is_array($call) && \is_array($call[1] ?? null) ? $call[1][0] ?? null : null;
            $message = $task instanceof Definition ? self::instantiate($scratch, $task->getArgument('$message')) : null;

            return $message instanceof Stringable ? (string) $message : null;
        } catch (Throwable) {
            return null;
        } finally {
            restore_error_handler();
        }
    }

    /**
     * The message definitions of the pass hold only constructor arguments, nested definitions and parameters.
     */
    private static function instantiate(ContainerBuilder $container, mixed $value): mixed
    {
        if ($value instanceof Definition) {
            $class = $value->getClass();
            if ($class === null || !class_exists($class)) {
                return null;
            }

            return new $class(...array_map(static fn (mixed $argument): mixed => self::instantiate($container, $argument), $value->getArguments()));
        }
        if (\is_array($value)) {
            return array_map(static fn (mixed $item): mixed => self::instantiate($container, $item), $value);
        }

        return $container->getParameterBag()->unescapeValue($container->getParameterBag()->resolveValue($value));
    }
}
