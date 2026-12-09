<?php

declare(strict_types=1);

namespace Msstc4Symfony\SloBundle\Test\Fixtures\MessageTask;

use Msstc4Symfony\SloBundle\Application\Attribute\IgnoreMonitoring;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final class IgnoredTaskMessageHandler
{
    #[IgnoreMonitoring('housekeeping only')]
    public function __invoke(IgnoredTaskMessage $message): string
    {
        return $message::class;
    }
}
