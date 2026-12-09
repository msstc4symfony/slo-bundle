<?php

declare(strict_types=1);

namespace Msstc4Symfony\SloBundle\Test\Fixtures\MessageTask\Invalid;

use Msstc4Symfony\SloBundle\Application\Attribute\Availability;
use Msstc4Symfony\SloBundle\Application\Attribute\Slo;
use Msstc4Symfony\SloBundle\Test\Fixtures\MessageTask\SyncPrices;

final class SecondSyncPricesHandler
{
    #[Slo(name: 'sync-prices-again', objectives: [new Availability(99.0)], deadline: '10m')]
    public function __invoke(SyncPrices $message): string
    {
        return $message::class;
    }
}
