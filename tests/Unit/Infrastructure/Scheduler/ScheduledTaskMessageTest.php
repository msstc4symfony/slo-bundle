<?php

declare(strict_types=1);

namespace Msstc4Symfony\SloBundle\Test\Unit\Infrastructure\Scheduler;

use Closure;
use Msstc4Symfony\SloBundle\Domain\Enum\PointType;
use Msstc4Symfony\SloBundle\Domain\ValueObject\PointId;
use Msstc4Symfony\SloBundle\Infrastructure\Scheduler\ScheduledTaskMessage;
use Msstc4Symfony\SloBundle\Test\Fixtures\MessageTask\IgnoredTaskMessage;
use Msstc4Symfony\SloBundle\Test\Fixtures\MessageTask\PlainMessage;
use Msstc4Symfony\SloBundle\Test\Fixtures\MessageTask\SyncPrices;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresMethod;
use PHPUnit\Framework\TestCase;
use stdClass;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\Messenger\Message\RedispatchMessage;
use Symfony\Component\Scheduler\Messenger\ServiceCallMessage;

final class ScheduledTaskMessageTest extends TestCase
{
    public function testMarkedClassIsATaskMessage(): void
    {
        $messages = new ScheduledTaskMessage([SyncPrices::class, IgnoredTaskMessage::class]);
        $message = new SyncPrices();

        self::assertTrue($messages->isTaskMessage($message));
        self::assertSame('message:' . SyncPrices::class, $this->idOf($message, $messages));
    }

    public function testSubclassOfAMarkedClassIsNot(): void
    {
        $messages = new ScheduledTaskMessage([stdClass::class]);
        $subclass = new class extends stdClass {};

        self::assertFalse($messages->isTaskMessage($subclass));
        self::assertNull($messages->pointOf($subclass));
    }

    public function testUnmarkedClassIsNoTaskMessage(): void
    {
        $messages = new ScheduledTaskMessage([SyncPrices::class]);

        self::assertFalse($messages->isTaskMessage(new PlainMessage()));
        self::assertNull($messages->pointOf(new PlainMessage()));
    }

    public function testCommandMessageIsATaskMessage(): void
    {
        self::assertTrue((new ScheduledTaskMessage())->isTaskMessage(new RunCommandMessage('app:sync-partners')));
    }

    #[RequiresMethod(ServiceCallMessage::class, 'getServiceId')]
    public function testServiceCallIsATaskMessage(): void
    {
        self::assertTrue((new ScheduledTaskMessage())->isTaskMessage(new ServiceCallMessage('app.cleanup')));
    }

    #[RequiresMethod(ServiceCallMessage::class, 'getServiceId')]
    public function testServiceCallWithTheDefaultMethodResolves(): void
    {
        self::assertSame('app.cleanup::__invoke', $this->idOf(new ServiceCallMessage('app.cleanup')));
    }

    #[RequiresMethod(ServiceCallMessage::class, 'getServiceId')]
    public function testServiceCallWithAMethodResolves(): void
    {
        self::assertSame('app.reports::daily', $this->idOf(new ServiceCallMessage('app.reports', 'daily')));
    }

    public function testCommandNameIsTheFirstArgumentOfTheInput(): void
    {
        self::assertSame('command:app:sync-partners', $this->idOf(new RunCommandMessage('app:sync-partners --full')));
    }

    public function testQuotedCommandNameFromArrayInputResolves(): void
    {
        $input = (string) new ArrayInput(['command' => 'app:sync-partners', '--full' => true]);

        self::assertStringStartsWith("'app:sync-partners'", $input);
        self::assertSame('command:app:sync-partners', $this->idOf(new RunCommandMessage($input)));
    }

    public function testUnterminatedQuoteIsTokenisedAsTheHandlerDoes(): void
    {
        // StringInput keeps a lone quote as a literal character instead of failing; the run then matches no SLO.
        self::assertSame("command:'unterminated", $this->idOf(new RunCommandMessage("'unterminated")));
    }

    /**
     * Messages are built lazily: providers run even when the class requirement skips the test.
     *
     * @return iterable<string, array{Closure(): object}>
     */
    public static function unresolvableProvider(): iterable
    {
        yield 'empty command input' => [static fn (): object => new RunCommandMessage('')];
        yield 'options only' => [static fn (): object => new RunCommandMessage('--full')];
        yield 'empty quoted command name' => [static fn (): object => new RunCommandMessage("'' --full")];
        yield 'empty service id' => [static fn (): object => new ServiceCallMessage('')];
        yield 'empty method' => [static fn (): object => new ServiceCallMessage('app.cleanup', '')];
        yield 'redispatch wrapper' => [static fn (): object => new RedispatchMessage(new ServiceCallMessage('x'), 'async')];
        yield 'any other message' => [static fn (): object => new stdClass()];
    }

    /**
     * @param Closure(): object $message
     */
    #[DataProvider('unresolvableProvider')]
    #[RequiresMethod(ServiceCallMessage::class, 'getServiceId')]
    public function testUnresolvableMessageHasNoPoint(Closure $message): void
    {
        self::assertNull((new ScheduledTaskMessage([SyncPrices::class]))->pointOf($message()));
    }

    private function idOf(object $message, ScheduledTaskMessage $messages = new ScheduledTaskMessage()): ?string
    {
        $point = $messages->pointOf($message);
        if ($point instanceof PointId) {
            self::assertSame(PointType::ScheduledTask, $point->type);
        }

        return $point?->id;
    }
}
