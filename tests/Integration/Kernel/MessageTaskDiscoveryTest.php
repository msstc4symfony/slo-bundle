<?php

declare(strict_types=1);

namespace Msstc4Symfony\SloBundle\Test\Integration\Kernel;

use Closure;
use Msstc4Symfony\SloBundle\Application\Discovery\HandlerInfo;
use Msstc4Symfony\SloBundle\Domain\Entity\SloDefinition;
use Msstc4Symfony\SloBundle\Domain\Enum\PointType;
use Msstc4Symfony\SloBundle\Domain\ValueObject\PointId;
use Msstc4Symfony\SloBundle\Domain\ValueObject\SloName;
use Msstc4Symfony\SloBundle\Domain\ValueObject\StoppedAfter;
use Msstc4Symfony\SloBundle\Infrastructure\Catalog\CompiledSloCatalog;
use Msstc4Symfony\SloBundle\Infrastructure\Scheduler\ScheduledTaskMessage;
use Msstc4Symfony\SloBundle\Test\Fixtures\MessageTask\IgnoredTaskMessage;
use Msstc4Symfony\SloBundle\Test\Fixtures\MessageTask\IgnoredTaskMessageHandler;
use Msstc4Symfony\SloBundle\Test\Fixtures\MessageTask\Invalid\AbstractMarked;
use Msstc4Symfony\SloBundle\Test\Fixtures\MessageTask\Invalid\AbstractMarkedHandler;
use Msstc4Symfony\SloBundle\Test\Fixtures\MessageTask\Invalid\SecondSyncPricesHandler;
use Msstc4Symfony\SloBundle\Test\Fixtures\MessageTask\PlainMessage;
use Msstc4Symfony\SloBundle\Test\Fixtures\MessageTask\PlainMessageHandler;
use Msstc4Symfony\SloBundle\Test\Fixtures\MessageTask\SyncPrices;
use Msstc4Symfony\SloBundle\Test\Fixtures\MessageTask\SyncPricesHandler;
use Msstc4Symfony\SloBundle\Test\Integration\TestContainer;
use Override;
use PHPUnit\Framework\Attributes\RequiresMethod;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Messenger\MessageBusInterface;

#[RequiresMethod(MessageBusInterface::class, 'dispatch')]
final class MessageTaskDiscoveryTest extends KernelTestCase
{
    #[Override]
    protected function setUp(): void
    {
        (new Filesystem())->remove(MessageTaskTestKernel::cacheRoot());
    }

    #[Override]
    protected function tearDown(): void
    {
        parent::tearDown();
        (new Filesystem())->remove(MessageTaskTestKernel::cacheRoot());
    }

    public function testMarkedMessageIsAScheduledTaskPoint(): void
    {
        $catalog = $this->catalog();
        $slo = $this->definition($catalog, 'sync-prices');

        self::assertSame(PointType::ScheduledTask, $slo->pointType());
        self::assertSame(['scheduled_task:message:' . SyncPrices::class], $this->points($slo));
        $stoppedAfter = $slo->stoppedAfter();
        self::assertInstanceOf(StoppedAfter::class, $stoppedAfter);
        self::assertSame(25 * 60, $stoppedAfter->minutes);
        self::assertSame([], $catalog->forPoint(PointId::of(PointType::MessengerMessage, SyncPrices::class)));
        self::assertSame(['message:' . IgnoredTaskMessage::class, 'message:' . SyncPrices::class], $catalog->extras()->scheduledTasks);
        $handled = array_map(static fn (HandlerInfo $handler): string => $handler->messageClass, $catalog->extras()->handlers);
        self::assertContains(PlainMessage::class, $handled);
        self::assertSame([], array_intersect([SyncPrices::class, IgnoredTaskMessage::class], $handled), 'a marked message has no Messenger handler info');
    }

    public function testUnmarkedMessageStaysAMessengerPoint(): void
    {
        $slo = $this->definition($this->catalog(), 'plain-message');

        self::assertSame(PointType::MessengerMessage, $slo->pointType());
        self::assertSame(['messenger_message:' . PlainMessage::class], $this->points($slo));
    }

    public function testIgnoredMarkedMessageIsIgnored(): void
    {
        self::assertSame(['scheduled_task:message:' . IgnoredTaskMessage::class => 'housekeeping only'], $this->catalog()->ignored());
    }

    public function testMarkedClassListReachesRuntime(): void
    {
        $container = TestContainer::compile([], static function (ContainerBuilder $container): void {
            foreach ([SyncPricesHandler::class, IgnoredTaskMessageHandler::class, PlainMessageHandler::class] as $handler) {
                $container->register($handler, $handler)->addTag('messenger.message_handler');
            }
        });

        self::assertSame([[IgnoredTaskMessage::class, SyncPrices::class]], $container->getDefinition(ScheduledTaskMessage::class)->getArguments());
    }

    public function testMarkedMessageClassIsAContainerResource(): void
    {
        $container = TestContainer::compile([], static function (ContainerBuilder $container): void {
            $container->register(SyncPricesHandler::class, SyncPricesHandler::class)->addTag('messenger.message_handler');
        });

        self::assertContains('reflection.' . SyncPrices::class, array_map(strval(...), $container->getResources()), 'adding or removing the mark rebuilds a debug container');
    }

    public function testMarkedMessageIsNamedByItsCanonicalClassName(): void
    {
        $container = TestContainer::compile([], static function (ContainerBuilder $container): void {
            $container->register(SyncPricesHandler::class, SyncPricesHandler::class)->addTag('messenger.message_handler', ['handles' => '\\' . SyncPrices::class]);
        });

        self::assertSame([[SyncPrices::class]], $container->getDefinition(ScheduledTaskMessage::class)->getArguments());
    }

    public function testSloOnTwoHandlersOfAMarkedMessageFails(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('scheduled_task:message:' . SyncPrices::class . ': #[Slo] is declared on 2 handlers');

        $this->compile(static function (ContainerBuilder $container): void {
            $container->register(SyncPricesHandler::class, SyncPricesHandler::class)->addTag('messenger.message_handler');
            $container->register(SecondSyncPricesHandler::class, SecondSyncPricesHandler::class)->addTag('messenger.message_handler');
        });
    }

    public function testMarkedAbstractMessageFails(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('scheduled_task:message:' . AbstractMarked::class . ': #[ScheduledTask] on an abstract class');

        $this->compile(static function (ContainerBuilder $container): void {
            $container->register(AbstractMarkedHandler::class, AbstractMarkedHandler::class)->addTag('messenger.message_handler');
        });
    }

    #[Override]
    protected static function getKernelClass(): string
    {
        return MessageTaskTestKernel::class;
    }

    private function catalog(): CompiledSloCatalog
    {
        self::bootKernel();
        $catalog = self::getContainer()->get(CompiledSloCatalog::class);
        self::assertInstanceOf(CompiledSloCatalog::class, $catalog);

        return $catalog;
    }

    /**
     * @param Closure(ContainerBuilder): void $configure
     */
    private function compile(Closure $configure): void
    {
        TestContainer::compile([], $configure);
    }

    /**
     * @param non-empty-string $name
     */
    private function definition(CompiledSloCatalog $catalog, string $name): SloDefinition
    {
        $definition = $catalog->get(SloName::fromString($name));
        self::assertInstanceOf(SloDefinition::class, $definition, $name . ' is defined');

        return $definition;
    }

    /**
     * @return list<non-empty-string>
     */
    private function points(SloDefinition $definition): array
    {
        return array_map(static fn (PointId $point): string => $point->toString(), $definition->points());
    }
}
