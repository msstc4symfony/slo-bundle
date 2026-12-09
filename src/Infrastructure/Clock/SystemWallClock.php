<?php

declare(strict_types=1);

namespace Msstc4Symfony\SloBundle\Infrastructure\Clock;

use Msstc4Symfony\SloBundle\Application\Port\WallClockInterface;
use Override;

/**
 * @internal
 */
final class SystemWallClock implements WallClockInterface
{
    #[Override]
    public function unixSeconds(): float
    {
        return microtime(true);
    }
}
