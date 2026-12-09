<?php

declare(strict_types=1);

namespace Msstc4Symfony\SloBundle\Application\Port;

/**
 * @internal
 */
interface WallClockInterface
{
    /**
     * Unix time in seconds with a fractional part.
     */
    public function unixSeconds(): float;
}
