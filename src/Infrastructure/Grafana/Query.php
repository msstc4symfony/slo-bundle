<?php

declare(strict_types=1);

namespace Msstc4Symfony\SloBundle\Infrastructure\Grafana;

/**
 * @internal
 */
final readonly class Query
{
    /**
     * @param non-empty-string $expr
     * @param bool $instant one evaluation at the end of the range, for a stat that shows only the last value
     * @param bool $table one row per series instead of a time series, for a table panel
     */
    public function __construct(
        public string $expr,
        public string $legend = '',
        public bool $instant = false,
        public bool $table = false,
    ) {
    }
}
