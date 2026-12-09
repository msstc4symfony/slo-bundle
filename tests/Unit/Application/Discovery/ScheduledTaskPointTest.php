<?php

declare(strict_types=1);

namespace Msstc4Symfony\SloBundle\Test\Unit\Application\Discovery;

use Msstc4Symfony\SloBundle\Application\Discovery\ScheduledTaskPoint;
use Msstc4Symfony\SloBundle\Domain\Enum\PointType;
use Msstc4Symfony\SloBundle\Domain\ValueObject\PointId;
use Msstc4Symfony\SloBundle\Test\Fixtures\MessageTask\SyncPrices;
use PHPUnit\Framework\TestCase;

final class ScheduledTaskPointTest extends TestCase
{
    public function testForMessage(): void
    {
        $point = ScheduledTaskPoint::forMessage(SyncPrices::class);

        self::assertSame('message:' . SyncPrices::class, $point->id);
        self::assertSame(PointType::ScheduledTask, $point->type);
        self::assertTrue(ScheduledTaskPoint::isMessage($point));
    }

    public function testOnlyAMessageTaskIsAMessage(): void
    {
        self::assertFalse(ScheduledTaskPoint::isMessage(ScheduledTaskPoint::forService('message:mailer', '__invoke')));
        self::assertFalse(ScheduledTaskPoint::isMessage(ScheduledTaskPoint::forCommand('message:send')));
        self::assertFalse(ScheduledTaskPoint::isMessage(PointId::of(PointType::LogicAction, 'message:send')));
        self::assertFalse(ScheduledTaskPoint::isMessage(PointId::of(PointType::MessengerMessage, SyncPrices::class)));
    }
}
