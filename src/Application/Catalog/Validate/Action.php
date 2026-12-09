<?php

declare(strict_types=1);

namespace Msstc4Symfony\SloBundle\Application\Catalog\Validate;

use Msstc4Symfony\SloBundle\Application\Binding\MetricBindingResolver;
use Msstc4Symfony\SloBundle\Application\Catalog\StoppedAfterResolver;
use Msstc4Symfony\SloBundle\Application\Catalog\StoppedAfterSource;
use Msstc4Symfony\SloBundle\Application\Discovery\ScheduledTaskPoint;
use Msstc4Symfony\SloBundle\Application\Discovery\SloDeclaration;
use Msstc4Symfony\SloBundle\Application\Generation\BurnRatePolicy;
use Msstc4Symfony\SloBundle\Application\Generation\GenerateRules\Action as GenerateRules;
use Msstc4Symfony\SloBundle\Application\Port\CatalogDiagnosticsInterface;
use Msstc4Symfony\SloBundle\Application\Port\RouteCatalogInterface;
use Msstc4Symfony\SloBundle\Domain\Enum\ObjectiveKind;
use Msstc4Symfony\SloBundle\Domain\Enum\PointType;
use Msstc4Symfony\SloBundle\Domain\Enum\StrategyPreference;
use Msstc4Symfony\SloBundle\Domain\Repository\SloCatalogInterface;
use Msstc4Symfony\SloBundle\Domain\ValueObject\Deadline;
use Msstc4Symfony\SloBundle\Domain\ValueObject\PointId;
use Msstc4Symfony\SloBundle\Domain\ValueObject\StoppedAfter;

/**
 * @internal
 */
final readonly class Action
{
    public function __construct(
        private SloCatalogInterface $catalog,
        private CatalogDiagnosticsInterface $diagnostics,
        private RouteCatalogInterface $routes,
        private MetricBindingResolver $bindings,
        private StoppedAfterResolver $stoppedAfter,
        private BurnRatePolicy $burnRates = new BurnRatePolicy(),
        private bool $prometheusRules = true,
        private bool $prometheusAlerts = true,
        private int $scrapeIntervalSeconds = 60,
    ) {
    }

    public function __invoke(): Output
    {
        $errors = [];
        $notices = [];

        foreach ($this->diagnostics->conflicts() as $name => $declarations) {
            foreach (\array_slice($declarations, 1) as $other) {
                $errors[] = $this->conflictMessage($name, $declarations[0], $other);
            }
        }

        foreach ($this->diagnostics->shared() as $name => $points) {
            $notices[] = \sprintf(
                'SLO %s is shared by %d points: %s',
                $name,
                \count($points),
                implode(', ', array_map(static fn (PointId $point): string => $point->toString(), $points)),
            );
        }

        foreach ($this->catalog->all() as $definition) {
            if ($definition->strategyPreference() !== StrategyPreference::Auto) {
                continue;
            }
            $objective = $definition->objective(ObjectiveKind::Latency);
            if ($objective !== null && $this->bindings->thresholdMissesBucket($definition, $objective)) {
                $notices[] = \sprintf(
                    'SLO %s: latency threshold %s is not a bucket of %s, uses dedicated counters',
                    $definition->name()->value,
                    $objective->threshold?->toString() ?? '-',
                    $this->bindings->histogramFor($definition->pointType()) ?? '-',
                );
            }
        }

        $warnings = [...$this->diagnostics->extras()->warnings, ...GenerateRules::configurationWarnings($this->prometheusRules, $this->prometheusAlerts)];
        foreach ($this->catalog->all() as $definition) {
            foreach ($definition->objectives() as $objective) {
                array_push($warnings, ...$this->burnRates->warnings($definition->name()->value, $objective->kind->value, $definition->window(), $objective->target));
            }
        }

        array_push($warnings, ...$this->syncOnlyWarnings(), ...$this->messageTaskIntervalWarnings(), ...$this->schedulerHandlerWarnings());
        [$stoppedAfterErrors, $stoppedAfterWarnings] = $this->stoppedAfterBelowScrapes();
        array_push($warnings, ...$stoppedAfterWarnings);

        $ignored = $this->diagnostics->extras()->httpIgnoredRoutes;
        foreach ($this->catalog->all() as $definition) {
            if ($definition->pointType() !== PointType::HttpRoute) {
                continue;
            }
            $name = $definition->name()->value;
            foreach ($definition->points() as $point) {
                $routes = $this->routes->routesFor($point->id);
                if ($routes === []) {
                    $errors[] = \sprintf('SLO %s: %s has no route', $name, $point->id);
                }
                foreach ($routes as $route) {
                    if (\in_array($route->name, $ignored, true)) {
                        $errors[] = \sprintf('SLO %s: route %s of %s is in the ignored routes of metrics-bundle (http.ignored_routes), it is never measured', $name, $route->name, $point->id);
                    }
                }
            }
        }

        array_push($errors, ...$this->deadlineErrors(), ...$stoppedAfterErrors);

        return new Output(
            $this->sorted($errors),
            $this->sorted($warnings),
            $this->sorted($notices),
        );
    }

    /**
     * A run still in progress is indistinguishable from an unfinished one when the deadline is shorter than a scrape.
     *
     * @return list<non-empty-string>
     */
    private function deadlineErrors(): array
    {
        $errors = [];
        foreach ($this->catalog->all() as $definition) {
            $deadline = $definition->runDeadline();
            if ($deadline instanceof Deadline && $deadline->seconds() < $this->scrapeIntervalSeconds) {
                $errors[] = \sprintf(
                    'SLO %s: deadline %s of scheduled_task points is below the scrape interval %ds (generation.prometheus.scrape_interval_seconds); runs still in progress would count as unfinished',
                    $definition->name()->value,
                    $deadline->toString(),
                    $this->scrapeIntervalSeconds,
                );
            }
        }

        return $errors;
    }

    /**
     * With fewer than two scrapes inside the interval, a task that runs on time can still look stopped. A declared value
     * is an error; a derived one only warns, the application cannot fix its schedule for the bundle.
     *
     * @return array{list<non-empty-string>, list<non-empty-string>} errors, warnings
     */
    private function stoppedAfterBelowScrapes(): array
    {
        $errors = [];
        $warnings = [];
        foreach ($this->catalog->all() as $definition) {
            foreach ($definition->points() as $point) {
                $resolved = $this->stoppedAfter->resolve($definition, $point);
                $interval = $resolved->value;
                if (!$interval instanceof StoppedAfter || $interval->seconds() >= 2 * $this->scrapeIntervalSeconds) {
                    continue;
                }
                $derived = $resolved->source === StoppedAfterSource::Derived;
                $message = \sprintf(
                    'SLO %s: %s stoppedAfter %s of scheduled task %s is below twice the scrape interval %ds (generation.prometheus.scrape_interval_seconds); the alert would fire between two scrapes%s',
                    $definition->name()->value,
                    $derived ? 'derived' : 'declared',
                    $interval->toString(),
                    $point->id,
                    $this->scrapeIntervalSeconds,
                    $derived ? '; declare stoppedAfter' : '',
                );
                if ($derived) {
                    $warnings[] = $message;
                } else {
                    $errors[] = $message;
                }
            }
        }

        return [$errors, $warnings];
    }

    /**
     * A hand-built schedule cannot be read, so the interval of a marked message is only ever declared.
     *
     * @return list<non-empty-string>
     */
    private function messageTaskIntervalWarnings(): array
    {
        $warnings = [];
        foreach ($this->catalog->all() as $definition) {
            foreach ($definition->points() as $point) {
                if (!str_starts_with($point->id, ScheduledTaskPoint::MESSAGE_PREFIX)) {
                    continue;
                }
                if ($this->stoppedAfter->resolve($definition, $point)->source === StoppedAfterSource::None) {
                    $warnings[] = \sprintf('scheduled task "%s" of SLO "%s" has no stopped-after interval: a hand-built schedule cannot be read, declare stoppedAfter', $point->id, $definition->name()->value);
                }
            }
        }

        return $warnings;
    }

    /**
     * @return list<non-empty-string>
     */
    private function schedulerHandlerWarnings(): array
    {
        $transports = [];
        foreach ($this->diagnostics->extras()->handlers as $handler) {
            if ($handler->fromTransport !== null && str_starts_with($handler->fromTransport, 'scheduler_')) {
                $transports[$handler->messageClass] ??= $handler->fromTransport;
            }
        }
        $warnings = [];
        foreach ($this->catalog->all() as $definition) {
            if ($definition->pointType() !== PointType::MessengerMessage) {
                continue;
            }
            foreach ($definition->points() as $point) {
                if (isset($transports[$point->id])) {
                    $warnings[] = \sprintf('SLO %s: %s is consumed from scheduler transport "%s" and measured as a Messenger message; mark %s with #[ScheduledTask] to measure it as a scheduled task', $definition->name()->value, $point->toString(), $transports[$point->id], $point->id);
                }
            }
        }

        return $warnings;
    }

    /**
     * metrics-bundle measures worker deliveries only, so an SLO on a message no worker consumes is dead.
     *
     * @return list<non-empty-string>
     */
    private function syncOnlyWarnings(): array
    {
        $async = [];
        foreach ($this->diagnostics->extras()->handlers as $handler) {
            $async[$handler->messageClass] = ($async[$handler->messageClass] ?? false) || $handler->async;
        }
        $warnings = [];
        foreach ($this->catalog->all() as $definition) {
            if ($definition->pointType() !== PointType::MessengerMessage) {
                continue;
            }
            foreach ($definition->points() as $point) {
                if (($async[$point->id] ?? true) === false) {
                    $warnings[] = \sprintf('SLO %s: %s is not consumed by a worker (routed nowhere or only to sync://); sync handling is not measured, the SLO never records events', $definition->name()->value, $point->toString());
                }
            }
        }

        return $warnings;
    }

    /**
     * @return non-empty-string
     */
    private function conflictMessage(string $name, SloDeclaration $left, SloDeclaration $right): string
    {
        $differences = DeclarationDiff::between($left->definition, $right->definition);
        $describe = static fn (bool $leftSide): string => $differences === []
            ? 'identical, declared twice'
            : implode(', ', array_map(static fn (FieldDifference $d): string => $d->field . ' ' . ($leftSide ? $d->left : $d->right), $differences));

        $message = \sprintf(
            'SLO %s is declared differently: %s (%s) vs %s (%s)',
            $name,
            $left->point->toString(),
            $describe(true),
            $right->point->toString(),
            $describe(false),
        );
        foreach ($differences as $difference) {
            $message .= \sprintf("\n  %s %s vs %s", $difference->field, $difference->left, $difference->right);
        }

        return $message;
    }

    /**
     * @param list<non-empty-string> $messages
     *
     * @return list<non-empty-string>
     */
    private function sorted(array $messages): array
    {
        $messages = array_values(array_unique($messages));
        sort($messages, SORT_STRING);

        return $messages;
    }
}
