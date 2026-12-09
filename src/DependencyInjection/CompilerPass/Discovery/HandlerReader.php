<?php

declare(strict_types=1);

namespace Msstc4Symfony\SloBundle\DependencyInjection\CompilerPass\Discovery;

use Msstc4Symfony\SloBundle\Application\Attribute\ScheduledTask;
use Msstc4Symfony\SloBundle\Application\Discovery\DiscoveryErrors;
use Msstc4Symfony\SloBundle\Application\Discovery\HandlerInfo;
use Msstc4Symfony\SloBundle\Application\Discovery\ScheduledTaskPoint;
use Msstc4Symfony\SloBundle\Domain\Enum\PointType;
use Msstc4Symfony\SloBundle\Domain\ValueObject\PointId;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionUnionType;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * A handler's #[Slo] means an SLO on the envelope of the handled message (spec 4.4), so the point is the message.
 * A message marked #[ScheduledTask] is a scheduled_task point instead: it yields no HandlerInfo and skips the
 * messenger-only checks (short class names), the one-handler rule still applies.
 *
 * @internal
 */
final readonly class HandlerReader
{
    public const TAG = 'messenger.message_handler';

    public function __construct(
        private AttributeReader $attributes,
        private DiscoveryErrors $errors,
    ) {
    }

    /**
     * @param list<non-empty-string> $failureTransports
     *
     * @return HandlerReadResult handlers sorted by handler and message
     */
    public function read(ContainerBuilder $container, array $failureTransports): HandlerReadResult
    {
        $found = [];
        /** @var array<non-empty-string, array<non-empty-string, bool>> $byMessage message => handler "Class::method" => declares #[Slo] */
        $byMessage = [];
        /** @var array<non-empty-string, class-string> $tasks */
        $tasks = [];
        foreach ($container->findTaggedServiceIds(self::TAG) as $id => $tags) {
            $class = ServiceClass::reflect($container, $id);
            if (!$class instanceof ReflectionClass) {
                continue;
            }
            foreach ($tags as $tag) {
                if (!\is_array($tag)) {
                    continue;
                }
                $method = $this->nonEmptyString($tag['method'] ?? null) ?? '__invoke';
                if (!$class->hasMethod($method)) {
                    continue;
                }
                $reflection = $class->getMethod($method);
                $handlerKey = $class->getName() . '::' . $method;
                $handles = $this->nonEmptyString($tag['handles'] ?? null);
                foreach ($handles !== null ? [$handles] : $this->messageTypes($reflection) as $message) {
                    if (isset($byMessage[$message][$handlerKey])) {
                        continue;
                    }
                    $task = $this->markedTask($container, $message);
                    $point = $task !== null ? ScheduledTaskPoint::forMessage($task) : PointId::of(PointType::MessengerMessage, $message);
                    $onMethod = $this->attributes->apply($point, $reflection);
                    $onClass = $this->attributes->apply($point, $class);
                    $byMessage[$message][$handlerKey] = $onMethod || $onClass;
                    if ($task !== null) {
                        $tasks[$message] = $task;

                        continue;
                    }
                    if ($onMethod || $onClass) {
                        $this->checkConcrete($message, $handlerKey);
                    }
                    $found[] = ['handler' => $class->getName(), 'message' => $message, 'fromTransport' => $this->nonEmptyString($tag['from_transport'] ?? null), 'method' => $method];
                }
            }
        }
        $handlers = $this->classify($found, MessengerRouting::fromContainer($container, $failureTransports, array_keys($byMessage)));
        usort($handlers, static fn (HandlerInfo $a, HandlerInfo $b): int => [$a->handlerClass, $a->messageClass] <=> [$b->handlerClass, $b->messageClass]);
        ksort($byMessage, SORT_STRING);
        $messageTasks = [];
        foreach ($tasks as $task) {
            if ($this->checkConcreteTask($task)) {
                $messageTasks[] = $task;
            }
        }
        sort($messageTasks, SORT_STRING);

        return new HandlerReadResult($handlers, $this->check($byMessage, $tasks), $messageTasks);
    }

    /**
     * @param list<array{handler: class-string, message: non-empty-string, fromTransport: non-empty-string|null, method: non-empty-string}> $found
     *
     * @return list<HandlerInfo>
     */
    private function classify(array $found, MessengerRouting $routing): array
    {
        $handlers = [];
        foreach ($found as $entry) {
            $handlers[] = new HandlerInfo($entry['handler'], $entry['message'], $routing->isAsync($entry['message'], $entry['fromTransport']), $entry['fromTransport'], $entry['method']);
        }

        return $handlers;
    }

    /**
     * @param array<non-empty-string, array<non-empty-string, bool>> $byMessage
     * @param array<non-empty-string, class-string> $tasks
     *
     * @return list<non-empty-string> warnings
     */
    private function check(array $byMessage, array $tasks): array
    {
        $warnings = [];
        /** @var array<string, array<non-empty-string, bool>> $shortNames short name => message => declares #[Slo] */
        $shortNames = [];
        foreach ($byMessage as $message => $handlers) {
            $sloHandlers = array_keys(array_filter($handlers));
            $task = $tasks[$message] ?? null;
            if ($task === null) {
                $shortNames[$this->shortName($message)][$message] = $sloHandlers !== [];
            }
            if ($sloHandlers === []) {
                continue;
            }
            $point = ($task !== null ? ScheduledTaskPoint::forMessage($task) : PointId::of(PointType::MessengerMessage, $message))->toString();
            if (\count($sloHandlers) > 1) {
                $this->errors->add(\sprintf('%s: #[Slo] is declared on %d handlers (%s); declare it on one handler, it measures the whole envelope.', $point, \count($sloHandlers), implode(', ', $sloHandlers)));
            } elseif (\count($handlers) > 1) {
                $warnings[] = \sprintf('%s has %d handlers (%s); its SLO measures the whole envelope.', $point, \count($handlers), implode(', ', array_keys($handlers)));
            }
        }

        foreach ($shortNames as $shortName => $messages) {
            foreach (array_keys(array_filter($messages)) as $message) {
                $others = array_diff_key($messages, [$message => true]);
                $sloOthers = array_keys(array_filter($others));
                $plainOthers = array_keys(array_diff_key($others, array_filter($others)));
                $point = PointType::MessengerMessage->value . ':' . $message;
                if ($sloOthers !== []) {
                    $this->errors->add(\sprintf('%s: short class name "%s" is also used by SLO message %s; metrics-bundle labels messages by short name.', $point, $shortName, implode(', ', $sloOthers)));
                } elseif ($plainOthers !== []) {
                    $warnings[] = \sprintf('%s: short class name "%s" is also used by message %s without an SLO; metrics-bundle labels messages by short name, so the SLO uses dedicated counters.', $point, $shortName, implode(', ', $plainOthers));
                }
            }
        }

        return $warnings;
    }

    /**
     * Runtime looks the point up by the dispatched message's concrete class, so an SLO on an interface or abstract
     * class would never record an event.
     *
     * @param non-empty-string $message
     */
    private function checkConcrete(string $message, string $handlerKey): void
    {
        $kind = class_exists($message) || interface_exists($message) ? $this->abstractKind(new ReflectionClass($message)) : null;
        if ($kind !== null) {
            $this->errors->add(\sprintf('%s: #[Slo] on %s handles %s; SLO events are matched by the concrete message class, declare the SLO on a handler of each concrete message instead.', PointType::MessengerMessage->value . ':' . $message, $handlerKey, $kind));
        }
    }

    /**
     * @param class-string $task
     *
     * @return bool whether the marked class is concrete
     */
    private function checkConcreteTask(string $task): bool
    {
        $kind = $this->abstractKind(new ReflectionClass($task));
        if ($kind !== null) {
            $this->errors->add(\sprintf('%s: #[ScheduledTask] on %s; runs are matched by the concrete message class, mark each concrete message instead.', ScheduledTaskPoint::forMessage($task)->toString(), $kind));
        }

        return $kind === null;
    }

    /**
     * @param ReflectionClass<object> $class
     *
     * @return 'an interface'|'an abstract class'|null
     */
    private function abstractKind(ReflectionClass $class): ?string
    {
        return match (true) {
            $class->isInterface() => 'an interface',
            $class->isAbstract() => 'an abstract class',
            default => null,
        };
    }

    /**
     * Reflected through the container so the class file is a resource: adding or removing the mark rebuilds a debug
     * container. The canonical name is the one runtime sees as `$message::class`.
     *
     * @param non-empty-string $message
     *
     * @return class-string|null the message class when it is marked #[ScheduledTask]
     */
    private function markedTask(ContainerBuilder $container, string $message): ?string
    {
        $class = $container->getReflectionClass($message, false);

        return $class instanceof ReflectionClass && $class->getAttributes(ScheduledTask::class) !== [] ? $class->getName() : null;
    }

    /**
     * @return list<non-empty-string>
     */
    private function messageTypes(ReflectionMethod $method): array
    {
        $type = ($method->getParameters()[0] ?? null)?->getType();
        $types = $type instanceof ReflectionUnionType ? $type->getTypes() : [$type];
        $messages = [];
        foreach ($types as $candidate) {
            if ($candidate instanceof ReflectionNamedType && !$candidate->isBuiltin() && $candidate->getName() !== '') {
                $messages[] = $candidate->getName();
            }
        }

        return $messages;
    }

    private function shortName(string $class): string
    {
        $position = strrpos($class, '\\');

        return $position === false ? $class : substr($class, $position + 1);
    }

    /**
     * @return non-empty-string|null
     */
    private function nonEmptyString(mixed $value): ?string
    {
        return \is_string($value) && $value !== '' ? $value : null;
    }
}
