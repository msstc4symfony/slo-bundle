<?php

declare(strict_types=1);

namespace Msstc4Symfony\SloBundle\Test\Fixtures\Scheduler;

use Symfony\Component\Scheduler\Attribute\AsCronTask;

final class MidnightTasks
{
    #[AsCronTask('#midnight')]
    public function purge(): string
    {
        return 'purged';
    }

    #[AsCronTask('#midnight', transports: 'async')]
    public function redispatched(): string
    {
        return 'redispatched';
    }
}
