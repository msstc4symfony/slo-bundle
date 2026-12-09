<?php

declare(strict_types=1);

namespace Msstc4Symfony\SloBundle\DependencyInjection\CompilerPass\Discovery;

use Override;
use Stringable;

/**
 * Stands in for a task's message so RecurringMessage::cron() hashes with the message's string. A named class, not an
 * anonymous one, because RecurringMessage serializes the message.
 *
 * @internal
 */
final readonly class ScheduleContext implements Stringable
{
    public function __construct(private string $context)
    {
    }

    #[Override]
    public function __toString(): string
    {
        return $this->context;
    }
}
