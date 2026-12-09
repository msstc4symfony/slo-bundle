<?php

declare(strict_types=1);

namespace Msstc4Symfony\SloBundle\Test\Unit\DependencyInjection\CompilerPass\Discovery;

use Msstc4Symfony\SloBundle\DependencyInjection\CompilerPass\Discovery\TaskMessageContext;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresMethod;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Message\RedispatchMessage;

#[RequiresMethod(RedispatchMessage::class, '__toString')]
final class TaskMessageContextTest extends TestCase
{
    /**
     * @return iterable<string, array{mixed}>
     */
    public static function falsyTransports(): iterable
    {
        yield 'null' => [null];
        yield 'empty string' => [''];
        yield 'zero string' => ['0'];
        yield 'empty list' => [[]];
    }

    #[DataProvider('falsyTransports')]
    public function testFalsyTransportsDoNotWrapTheMessage(mixed $transports): void
    {
        self::assertSame(
            TaskMessageContext::of(null, 'app.task', '__invoke', []),
            TaskMessageContext::of(null, 'app.task', '__invoke', ['transports' => $transports]),
        );
    }

    public function testTruthyTransportsWrapTheMessage(): void
    {
        self::assertNotSame(
            TaskMessageContext::of(null, 'app.task', '__invoke', []),
            TaskMessageContext::of(null, 'app.task', '__invoke', ['transports' => 'async']),
        );
        self::assertNotSame(
            TaskMessageContext::of(null, 'app.task', '__invoke', []),
            TaskMessageContext::of(null, 'app.task', '__invoke', ['transports' => ['async']]),
        );
    }
}
