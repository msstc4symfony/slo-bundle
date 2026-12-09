<?php

declare(strict_types=1);

namespace Msstc4Symfony\SloBundle\Test\Unit\DependencyInjection\CompilerPass\Discovery;

use Msstc4Symfony\SloBundle\DependencyInjection\CompilerPass\Discovery\TaskMessageContext;
use Msstc4Symfony\SloBundle\Test\Fixtures\Scheduler\CleanupTask;
use Msstc4Symfony\SloBundle\Test\Fixtures\Scheduler\MidnightCommand;
use Msstc4Symfony\SloBundle\Test\Fixtures\Scheduler\ReportTasks;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresMethod;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\Messenger\Envelope;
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
        $container = new ContainerBuilder();
        // Symfony 8.2 rejects a task method the class does not have.
        $container->register('app.reports', ReportTasks::class);

        self::assertSame('@app.reports::daily via async, sync', TaskMessageContext::of($container, 'app.reports', self::CRON + ['method' => 'daily', 'transports' => ['async', 'sync']]));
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

    public function testArrayArgumentsGiveTheInputSymfonyBuildsForThem(): void
    {
        $container = new ContainerBuilder();
        $container->register('app.midnight', MidnightCommand::class)->addTag('console.command');
        $context = TaskMessageContext::of($container, 'app.midnight', self::CRON + ['arguments' => ['--full' => true]]);

        // Symfony 7.4.0 casts the array to "Array"; later releases build an ArrayInput.
        self::assertContains($context, ['app:midnight Array', (string) new ArrayInput(['command' => 'app:midnight', '--full' => true])]);
    }

    /**
     * @return iterable<string, array{string|array<string, string>}>
     */
    public static function envArguments(): iterable
    {
        yield 'string' => ['--token=%env(TOKEN)%'];
        yield 'array' => [['--token' => '%env(TOKEN)%']];
        yield 'parameter reading an env var' => ['--token=%app.token%'];
    }

    /**
     * @param string|array<string, string> $arguments
     */
    #[DataProvider('envArguments')]
    public function testArgumentsReadingAnEnvVarHaveNoContext(string|array $arguments): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('app.token', '%env(TOKEN)%');
        $container->register('app.midnight', MidnightCommand::class)->addTag('console.command');

        self::assertNull(TaskMessageContext::of($container, 'app.midnight', self::CRON + ['arguments' => $arguments]));
    }

    /**
     * @return iterable<string, array{array<string, int|string>}>
     */
    public static function unhashedTags(): iterable
    {
        yield 'periodic' => [['trigger' => 'every', 'frequency' => 60]];
        yield 'plain cron' => [['trigger' => 'cron', 'expression' => '0 3 * * *']];
    }

    /**
     * @param array<string, int|string> $tag
     */
    #[DataProvider('unhashedTags')]
    public function testATagThatHashesNothingNeedsNoMessage(array $tag): void
    {
        // An unknown service would give null if the pass ran.
        self::assertSame('', TaskMessageContext::of(new ContainerBuilder(), 'app.missing', $tag));
    }

    public function testNamedDefinitionArgumentsAreInstantiated(): void
    {
        $definition = new Definition(Envelope::class, [
            '$message' => new Definition(RunCommandMessage::class, ['$input' => 'app:midnight']),
            '$stamps' => [],
        ]);
        $envelope = (new ReflectionMethod(TaskMessageContext::class, 'instantiate'))->invoke(null, new ContainerBuilder(), $definition);

        self::assertInstanceOf(Envelope::class, $envelope);
        $message = $envelope->getMessage();
        self::assertInstanceOf(RunCommandMessage::class, $message);
        self::assertSame('app:midnight', $message->input);
    }

    public function testATagSymfonyRejectsHasNoContext(): void
    {
        $container = new ContainerBuilder();
        $container->register('app.missing', 'App\\MissingCommand')->addTag('console.command');

        self::assertNull(TaskMessageContext::of($container, 'app.missing', self::CRON));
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
