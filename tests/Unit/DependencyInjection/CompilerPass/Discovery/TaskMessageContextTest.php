<?php

declare(strict_types=1);

namespace Msstc4Symfony\SloBundle\Test\Unit\DependencyInjection\CompilerPass\Discovery;

use Msstc4Symfony\SloBundle\DependencyInjection\CompilerPass\Discovery\TaskMessageContext;
use Msstc4Symfony\SloBundle\Test\Fixtures\Scheduler\CleanupTask;
use Msstc4Symfony\SloBundle\Test\Fixtures\Scheduler\MidnightCommand;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresMethod;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Messenger\Message\RedispatchMessage;
use Symfony\Component\Scheduler\DependencyInjection\AddScheduleMessengerPass;

#[RequiresMethod(AddScheduleMessengerPass::class, 'process')]
#[RequiresMethod(RedispatchMessage::class, '__toString')]
final class TaskMessageContextTest extends TestCase
{
    private const CRON = ['trigger' => 'cron', 'expression' => '#midnight'];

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
        self::assertSame('@app.task', $this->context(self::CRON + ['transports' => $transports]));
    }

    public function testTruthyTransportsWrapTheMessage(): void
    {
        self::assertSame('@app.task via async', $this->context(self::CRON + ['transports' => 'async']));
        self::assertSame('@app.task::run via async, sync', $this->context(self::CRON + ['method' => 'run', 'transports' => ['async', 'sync']]));
    }

    public function testACommandTaskRunsItsNameWithTheArguments(): void
    {
        $container = new ContainerBuilder();
        $container->register('app.midnight', MidnightCommand::class)->addTag('console.command');

        self::assertSame('app:midnight --dry-run', TaskMessageContext::of($container, 'app.midnight', self::CRON + ['arguments' => '--dry-run']));
    }

    public function testParametersInTheArgumentsAreResolved(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('app.mode', 'full');
        $container->register('app.midnight', MidnightCommand::class)->addTag('console.command');

        self::assertSame('app:midnight --mode=full --rate=50%', TaskMessageContext::of($container, 'app.midnight', self::CRON + ['arguments' => '--mode=%app.mode% --rate=50%%']));
    }

    public function testATagSymfonyRejectsHasNoContext(): void
    {
        self::assertNull($this->context(['expression' => '#midnight']));
    }

    public function testAnUnknownServiceHasNoContext(): void
    {
        self::assertNull(TaskMessageContext::of(new ContainerBuilder(), 'app.missing', self::CRON));
    }

    /**
     * @param array<string, mixed> $tag
     */
    private function context(array $tag): ?string
    {
        $container = new ContainerBuilder();
        $container->register('app.task', CleanupTask::class);

        return TaskMessageContext::of($container, 'app.task', $tag);
    }
}
