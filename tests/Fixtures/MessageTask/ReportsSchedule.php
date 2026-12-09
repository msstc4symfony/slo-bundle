<?php

declare(strict_types=1);

namespace Msstc4Symfony\SloBundle\Test\Fixtures\MessageTask;

use Override;
use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\Scheduler\Attribute\AsSchedule;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;

/**
 * A schedule built by hand: the bundle discovers none of its tasks, it measures them by message type.
 */
#[AsSchedule('reports')]
final class ReportsSchedule implements ScheduleProviderInterface
{
    #[Override]
    public function getSchedule(): Schedule
    {
        return (new Schedule())->add(
            RecurringMessage::every('1 hour', new SyncPrices()),
            RecurringMessage::every('1 hour', new RunCommandMessage('app:sync-partners')),
        );
    }
}
