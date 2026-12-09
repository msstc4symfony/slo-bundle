<?php

declare(strict_types=1);

namespace Msstc4Symfony\SloBundle\Test\Fixtures\MessageTask;

use Msstc4Symfony\SloBundle\Application\Attribute\Availability;
use Msstc4Symfony\SloBundle\Application\Attribute\Slo;
use RuntimeException;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final class SyncPricesHandler
{
    public static bool $failing = false;

    #[Slo(name: 'sync-prices', objectives: [new Availability(99.0)], deadline: '10m', stoppedAfter: '25h')]
    public function __invoke(SyncPrices $message): string
    {
        if (self::$failing) {
            throw new RuntimeException('Price sync failed.');
        }

        return $message::class;
    }
}
