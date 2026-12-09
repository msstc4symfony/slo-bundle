<?php

declare(strict_types=1);

namespace Msstc4Symfony\SloBundle\Infrastructure\Grafana;

use Msstc4Symfony\SloBundle\Application\Binding\Matcher;
use Msstc4Symfony\SloBundle\Application\Catalog\StoppedAfterResolver;
use Msstc4Symfony\SloBundle\Application\Generation\BoundObjective;
use Msstc4Symfony\SloBundle\Application\Generation\GenerateDashboards\DashboardContext;
use Msstc4Symfony\SloBundle\Domain\Enum\PointType;
use Msstc4Symfony\SloBundle\Domain\ValueObject\StoppedAfter;
use Msstc4Symfony\SloBundle\Infrastructure\MetricsBundle\SloMetric;
use Msstc4Symfony\SloBundle\Infrastructure\Prometheus\PromQlBuilder;
use Msstc4Symfony\SloBundle\Infrastructure\Prometheus\PromQlRenderer;
use Override;
use stdClass;

/**
 * @internal
 */
final readonly class ScheduledTasks implements DashboardInterface
{
    public function __construct(
        private PanelFactory $panels,
        private SloRows $sloRows,
        private StoppedAfterResolver $stoppedAfter,
    ) {
    }

    #[Override]
    public function title(): string
    {
        return 'Scheduled Tasks';
    }

    #[Override]
    public function slug(): string
    {
        return 'scheduled-tasks';
    }

    #[Override]
    public function panels(DashboardContext $context): array
    {
        $objectives = array_values(array_filter(
            $context->objectives,
            static fn (BoundObjective $bound): bool => $bound->definition->pointType() === PointType::ScheduledTask,
        ));
        if ($objectives === []) {
            return [$this->panels->markdown('Scheduled tasks', 'No scheduled task has an SLO.', height: 4)];
        }

        return [
            $this->panels->timeseries('Runs started by task', [new Query(\sprintf('sum by (task) (%s)', BaseSeries::rate(SloMetric::SCHEDULED_TASK_STARTED->value)), '{{task}}')], 'ops'),
            $this->panels->timeseries('Runs finished by task and outcome', [new Query(\sprintf('sum by (task, outcome) (%s)', BaseSeries::rate(SloMetric::SCHEDULED_TASK_FINISHED->value)), '{{task}} {{outcome}}')], 'ops'),
            $this->panels->timeseries('p95 run duration by task', [new Query(BaseSeries::quantile(0.95, SloMetric::SCHEDULED_TASK_DURATION->value, 'le, task'), '{{task}}')], 's'),
            $this->panels->stat('Runs counted unfinished over the time range', new Query($this->unfinishedRuns(), '{{slo}}', instant: true), 'none', [
                ['color' => 'green', 'value' => null],
                ['color' => 'red', 'value' => 1.0],
            ], width: 12, height: 8),
            $this->sinceLastStart($objectives),
            ...$this->sloRows->panels($objectives),
        ];
    }

    /**
     * The step record the SLO rules count, once per SLO: whole runs, unlike started minus finished counters, which are
     * fractional over a range and multiplied when replicas export one shared storage.
     *
     * @return non-empty-string
     */
    private function unfinishedRuns(): string
    {
        return \sprintf('sum by (slo) (sum_over_time(%s{application="$application",objective=""}[$__range]))', PromQlBuilder::UNFINISHED_RUNS_RECORD);
    }

    /**
     * @param non-empty-list<BoundObjective> $objectives
     */
    private function sinceLastStart(array $objectives): Panel
    {
        $tasks = [];
        $intervals = [];
        foreach ($objectives as $bound) {
            foreach ($bound->definition->points() as $point) {
                $tasks[$point->id] = true;
                $value = $this->stoppedAfter->resolve($bound->definition, $point)->value;
                // The alert with the smallest interval fires first.
                if ($value instanceof StoppedAfter) {
                    $intervals[$point->id] = min($intervals[$point->id] ?? $value->seconds(), $value->seconds());
                }
            }
        }
        $tasks = array_map(strval(...), array_keys($tasks));
        sort($tasks, SORT_STRING);
        ksort($intervals, SORT_STRING);

        $gauge = BaseSeries::of(SloMetric::SCHEDULED_TASK_LAST_STARTED->value, PromQlRenderer::matcher(Matcher::regex('task', PromQlRenderer::alternation($tasks))));
        $queries = [new Query(\sprintf('time() - max by (task) (%s)', $gauge), instant: true, table: true)];
        if ($intervals !== []) {
            $queries[] = new Query(
                implode(' or ', array_map(
                    static fn (string $task, int $seconds): string => \sprintf('label_replace(vector(%d), "task", "%s", "", "")', $seconds, addcslashes($task, '"\\')),
                    array_map(strval(...), array_keys($intervals)),
                    $intervals,
                )),
                instant: true,
                table: true,
            );
        }

        return $this->panels->table('Since last start', $queries, 's', [
            ['id' => 'merge', 'options' => new stdClass()],
            ['id' => 'organize', 'options' => [
                'excludeByName' => ['Time' => true],
                'renameByName' => ['Value' => 'Since last start', 'Value #A' => 'Since last start', 'Value #B' => 'Stopped after'],
            ]],
            ['id' => 'sortBy', 'options' => ['sort' => [['field' => 'task']]]],
        ], width: 12, height: 8);
    }
}
