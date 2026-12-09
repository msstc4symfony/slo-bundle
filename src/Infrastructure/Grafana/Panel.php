<?php

declare(strict_types=1);

namespace Msstc4Symfony\SloBundle\Infrastructure\Grafana;

use InvalidArgumentException;
use stdClass;

/**
 * A panel without `id` and `gridPos`: DashboardBuilder assigns both while laying the dashboard out.
 *
 * Shapes: ThresholdStep is one colour step of a threshold scale (the base step has no value); ValueMapping is a range
 * value mapping of a stat panel; FieldDefaults is `fieldConfig.defaults` of a query panel; PanelOptions are the panel
 * `options`, whose keys depend on the panel type; TargetJson is one query of a panel; Transformation is one Grafana data
 * transformation of a table (an empty `options` must encode as a JSON object, hence stdClass); PanelJson is the panel
 * JSON without `id` and `gridPos`.
 *
 * @phpstan-type ThresholdStep array{color: non-empty-string, value: float|null}
 * @phpstan-type ValueMapping array{type: 'range', options: array{from: int|float, to: int|float, result: array{color: non-empty-string, index: non-negative-int, text: string}}}
 * @phpstan-type FieldDefaults array{
 *     unit: string,
 *     noValue?: string,
 *     color?: array{mode: 'thresholds'},
 *     thresholds?: array{mode: 'absolute', steps: list<ThresholdStep>},
 *     mappings?: list<ValueMapping>,
 *     min?: float,
 *     max?: float,
 * }
 * @phpstan-type PanelOptions array<non-empty-string, bool|string|array<array-key, mixed>>
 * @phpstan-type TargetJson array{datasource: array{type: 'prometheus', uid: non-empty-string}, expr: string, legendFormat: string, refId: non-empty-string, instant?: true, range?: false, format?: 'table'}
 * @phpstan-type Transformation array{id: 'merge'|'organize'|'sortBy', options: stdClass|array<string, array<string, bool|string>>|array{sort: list<array{field: non-empty-string}>}}
 * @phpstan-type PanelJson array{
 *     type: 'timeseries'|'stat'|'gauge'|'table'|'text'|'row',
 *     title: string,
 *     datasource?: array{type: 'prometheus', uid: non-empty-string},
 *     fieldConfig?: array{defaults: FieldDefaults, overrides: list<never>},
 *     options?: PanelOptions,
 *     targets?: list<TargetJson>,
 *     transformations?: list<Transformation>,
 *     collapsed?: bool,
 *     panels?: list<never>,
 * }
 *
 * @internal
 */
final readonly class Panel
{
    public const GRID_COLUMNS = 24;

    /**
     * @param PanelJson $json
     * @param int $width in grid columns, 1..GRID_COLUMNS (checked at runtime)
     * @param int $height in grid rows, at least 1 (checked at runtime)
     */
    public function __construct(
        public array $json,
        public int $width,
        public int $height,
    ) {
        if ($width < 1 || $width > self::GRID_COLUMNS || $height < 1) {
            throw new InvalidArgumentException(\sprintf('Panel size %dx%d is outside the %d column grid.', $width, $height, self::GRID_COLUMNS));
        }
    }
}
