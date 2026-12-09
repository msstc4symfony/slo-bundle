<?php

declare(strict_types=1);

namespace Msstc4Symfony\SloBundle\DependencyInjection\CompilerPass\Discovery;

use Stringable;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\ParameterBag\EnvPlaceholderParameterBag;
use Symfony\Component\Messenger\Envelope;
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
     * Never throws. '' when the tag is no hashed cron (nothing hashes with it); null when symfony/scheduler is absent, its
     * pass rejects the tag or the arguments read an env var (its value is only known at run time).
     *
     * @param array<array-key, mixed> $tag
     */
    public static function of(ContainerBuilder $container, string $serviceId, array $tag): ?string
    {
        if (!self::isHashedCron($tag)) {
            return '';
        }
        if (!class_exists(AddScheduleMessengerPass::class) || !$container->hasDefinition($serviceId) || self::readsEnv($tag['arguments'] ?? null)) {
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
            $message = $task instanceof Definition ? self::argument($scratch, $task->getArgument('$message')) : null;
            // RecurringMessage::cron() hashes the message inside an Envelope (stamps, Symfony 8.2).
            $message = $message instanceof Envelope ? $message->getMessage() : $message;
            if (!$message instanceof Stringable) {
                return null;
            }
            $context = (string) $message;
            $bag = $container->getParameterBag();

            return $bag instanceof EnvPlaceholderParameterBag && str_contains($context, $bag->getEnvPlaceholderUniquePrefix()) ? null : $context;
        } catch (Throwable) {
            return null;
        } finally {
            restore_error_handler();
        }
    }

    /**
     * @param array<array-key, mixed> $tag
     */
    private static function isHashedCron(array $tag): bool
    {
        // Symfony 7.4.0 treats any "#" as hashed, 8.1 only one starting a field; "1#2" then hashes nothing either way.
        return ($tag['trigger'] ?? null) === 'cron' && \is_string($tag['expression'] ?? null) && str_contains($tag['expression'], '#');
    }

    private static function readsEnv(mixed $arguments): bool
    {
        if (\is_string($arguments)) {
            return str_contains($arguments, '%env(');
        }

        foreach (\is_array($arguments) ? $arguments : [] as $argument) {
            if (self::readsEnv($argument)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The message definitions of the pass hold only constructor arguments (named "$name" for stamps), nested
     * definitions and parameters. The value is mixed because Definition arguments are untyped.
     *
     * @return object|array<array-key, mixed>|bool|float|int|string|null
     */
    private static function argument(ContainerBuilder $container, mixed $value): object|array|bool|float|int|string|null
    {
        if ($value instanceof Definition) {
            return self::instantiate($container, $value);
        }
        if (\is_array($value)) {
            return array_map(static fn (mixed $item): object|array|bool|float|int|string|null => self::argument($container, $item), $value);
        }
        $resolved = $container->getParameterBag()->unescapeValue($container->getParameterBag()->resolveValue($value));

        return \is_object($resolved) || \is_array($resolved) || \is_scalar($resolved) ? $resolved : null;
    }

    private static function instantiate(ContainerBuilder $container, Definition $definition): ?object
    {
        $class = $definition->getClass();
        if ($class === null || !class_exists($class)) {
            return null;
        }
        $arguments = [];
        foreach ($definition->getArguments() as $key => $argument) {
            $arguments[\is_string($key) ? ltrim($key, '$') : $key] = self::argument($container, $argument);
        }

        return new $class(...$arguments);
    }
}
