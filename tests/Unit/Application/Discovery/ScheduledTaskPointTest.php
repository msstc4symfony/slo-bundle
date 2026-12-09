<?php

declare(strict_types=1);

namespace Msstc4Symfony\SloBundle\Test\Unit\Application\Discovery;

use Msstc4Symfony\SloBundle\Application\Discovery\ScheduledTaskPoint;
use Msstc4Symfony\SloBundle\Domain\Enum\PointType;
use Msstc4Symfony\SloBundle\Test\Fixtures\MessageTask\SyncPrices;
use PHPUnit\Framework\TestCase;

final class ScheduledTaskPointTest extends TestCase
{
    public function testForMessage(): void
    {
        $point = ScheduledTaskPoint::forMessage(SyncPrices::class);

        self::assertSame('message:' . SyncPrices::class, $point->id);
        self::assertSame(PointType::ScheduledTask, $point->type);
    }
}
