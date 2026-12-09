<?php

declare(strict_types=1);

namespace Msstc4Symfony\SloBundle\Test\Fixtures\Scheduler;

use Msstc4Symfony\SloBundle\Application\Attribute\Availability;
use Msstc4Symfony\SloBundle\Application\Attribute\Slo;
use Symfony\Component\Scheduler\Attribute\AsPeriodicTask;

#[AsPeriodicTask(frequency: '1 day')]
#[AsPeriodicTask(frequency: '1 hour')]
#[Slo('feed.poll', [new Availability(99)], deadline: '5m')]
final class FeedPollTask
{
    public function __invoke(): string
    {
        return 'polled';
    }
}
