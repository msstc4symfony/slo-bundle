<?php

declare(strict_types=1);

namespace Msstc4Symfony\SloBundle\Application\Catalog;

/**
 * @internal
 */
enum StoppedAfterSource: string
{
    case Declared = 'declared';
    case Derived = 'derived';
    case Off = 'off';
    case None = 'none';
}
