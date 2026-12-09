<?php

declare(strict_types=1);

namespace Msstc4Symfony\SloBundle\Application\Catalog;

use Msstc4Symfony\SloBundle\Domain\ValueObject\StoppedAfter;

/**
 * @internal
 */
final readonly class ResolvedStoppedAfter
{
    /**
     * @param StoppedAfter|null $value null for Off and None
     */
    public function __construct(
        public ?StoppedAfter $value,
        public StoppedAfterSource $source,
    ) {
    }
}
