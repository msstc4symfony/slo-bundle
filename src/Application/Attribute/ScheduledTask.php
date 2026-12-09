<?php

declare(strict_types=1);

namespace Msstc4Symfony\SloBundle\Application\Attribute;

use Attribute;

/**
 * Marks a Messenger message class as a scheduled task: #[Slo] / #[IgnoreMonitoring] on its handler then target the
 * scheduled_task point `message:<FQCN>` instead of the messenger_message point.
 */
#[Attribute(Attribute::TARGET_CLASS)]
final readonly class ScheduledTask
{
}
