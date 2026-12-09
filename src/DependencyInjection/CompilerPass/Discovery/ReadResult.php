<?php

declare(strict_types=1);

namespace Msstc4Symfony\SloBundle\DependencyInjection\CompilerPass\Discovery;

/**
 * What a discovery reader found plus the validate warnings it raised.
 *
 * @template TItem of object
 *
 * @internal
 */
final readonly class ReadResult
{
    /**
     * @param list<TItem> $items
     * @param list<non-empty-string> $warnings
     * @param list<class-string> $messageTasks message classes marked #[ScheduledTask] (HandlerReader only), sorted
     */
    public function __construct(
        public array $items,
        public array $warnings,
        public array $messageTasks = [],
    ) {
    }
}
