<?php

declare(strict_types=1);

namespace Msstc4Symfony\SloBundle\DependencyInjection\CompilerPass\Discovery;

use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\Messenger\Message\RedispatchMessage;
use Symfony\Component\Scheduler\Messenger\ServiceCallMessage;

/**
 * The string of the message AddScheduleMessengerPass builds for one `scheduler.task` tag: RecurringMessage::cron()
 * hashes a hashed expression with it.
 *
 * @internal
 */
final class TaskMessageContext
{
    private function __construct()
    {
    }

    /**
     * @param non-empty-string|null $commandName null for a service task
     * @param array<array-key, mixed> $tag
     */
    public static function of(?string $commandName, string $serviceId, string $method, array $tag): string
    {
        $message = $commandName !== null ? self::command($commandName, $tag) : self::service($serviceId, $method, $tag);
        $transports = self::transports($tag);
        if ($transports === null || !class_exists(RedispatchMessage::class)) {
            return $message;
        }

        // RecurringMessage::cron() unwraps envelopes only, so a redispatched task hashes with the wrapper's string.
        return (string) new RedispatchMessage(new ScheduleContext($message), $transports);
    }

    /**
     * AddScheduleMessengerPass redispatches when the attribute is truthy in PHP terms (so not for "", "0" or []).
     *
     * @param array<array-key, mixed> $tag
     *
     * @return non-empty-string|non-empty-list<string>|null
     */
    private static function transports(array $tag): string|array|null
    {
        $transports = $tag['transports'] ?? null;
        if (\is_string($transports)) {
            return $transports === '' || $transports === '0' ? null : $transports;
        }
        if (!\is_array($transports) || $transports === []) {
            return null;
        }

        return array_values(array_map(static fn (mixed $transport): string => \is_scalar($transport) ? (string) $transport : '', $transports));
    }

    /**
     * @param array<array-key, mixed> $tag
     */
    private static function command(string $name, array $tag): string
    {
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
    private static function service(string $id, string $method, array $tag): string
    {
        if (!class_exists(ServiceCallMessage::class)) {
            return '';
        }

        return (string) new ServiceCallMessage($id, $method, (array) ($tag['arguments'] ?? []));
    }
}
