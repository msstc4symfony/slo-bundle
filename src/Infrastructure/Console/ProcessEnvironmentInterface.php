<?php

declare(strict_types=1);

namespace Msstc4Symfony\SloBundle\Infrastructure\Console;

/**
 * @internal
 */
interface ProcessEnvironmentInterface
{
    public function isCli(): bool;

    /**
     * An interactive run has a terminal on stdin; cron, systemd timers and CI do not.
     */
    public function stdinIsTerminal(): bool;
}
