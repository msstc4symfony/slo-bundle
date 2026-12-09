<?php

declare(strict_types=1);

namespace Msstc4Symfony\SloBundle\DependencyInjection\CompilerPass\Discovery;

use Msstc4Symfony\SloBundle\Application\Discovery\HandlerInfo;

/**
 * What HandlerReader found: handlers, the validate warnings it raised and the message classes marked #[ScheduledTask].
 *
 * @internal
 */
final readonly class HandlerReadResult
{
    /**
     * @param list<HandlerInfo> $items
     * @param list<non-empty-string> $warnings
     * @param list<class-string> $messageTasks sorted
     */
    public function __construct(
        public array $items,
        public array $warnings,
        public array $messageTasks,
    ) {
    }
}
