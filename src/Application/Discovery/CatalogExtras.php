<?php

declare(strict_types=1);

namespace Msstc4Symfony\SloBundle\Application\Discovery;

/**
 * Compile-time facts besides the SLO definitions, consumed by validation, coverage and strategy resolution.
 *
 * @internal
 */
final readonly class CatalogExtras
{
    /**
     * @param array<class-string, list<non-empty-string>> $controllers every discovered public action method
     * @param list<HandlerInfo> $handlers
     * @param list<TaggedPoint> $taggedPoints
     * @param list<non-empty-string> $operations
     * @param list<non-empty-string> $failureTransports
     * @param array<non-empty-string, list<float>> $metricBuckets histogram name => buckets, only for declared histograms
     * @param list<string> $httpIgnoredRoutes
     * @param list<non-empty-string> $warnings
     * @param array<non-empty-string, class-string> $controllerServices controller service id => class, only ids that differ from the class name
     * @param bool $hasHttpPoints an http_route point carries an SLO or a conflicting SLO name; set by CatalogAssembler
     * @param list<non-empty-string> $scheduledTasks ids of the discovered scheduled_task points, sorted
     * @param array<non-empty-string, positive-int> $scheduledTaskIntervals scheduled_task point id => stopped-after minutes derived from its schedule
     */
    public function __construct(
        public array $controllers = [],
        public array $handlers = [],
        public array $taggedPoints = [],
        public array $operations = [],
        public array $failureTransports = [],
        public array $metricBuckets = [],
        public array $httpIgnoredRoutes = [],
        public array $warnings = [],
        public array $controllerServices = [],
        public bool $hasHttpPoints = false,
        public array $scheduledTasks = [],
        public array $scheduledTaskIntervals = [],
    ) {
    }

    /**
     * @param array<non-empty-string, positive-int> $scheduledTaskIntervals
     */
    public function withScheduledTaskIntervals(array $scheduledTaskIntervals): self
    {
        return new self(
            $this->controllers,
            $this->handlers,
            $this->taggedPoints,
            $this->operations,
            $this->failureTransports,
            $this->metricBuckets,
            $this->httpIgnoredRoutes,
            $this->warnings,
            $this->controllerServices,
            $this->hasHttpPoints,
            $this->scheduledTasks,
            $scheduledTaskIntervals,
        );
    }

    public function withHttpPoints(bool $hasHttpPoints): self
    {
        return new self(
            $this->controllers,
            $this->handlers,
            $this->taggedPoints,
            $this->operations,
            $this->failureTransports,
            $this->metricBuckets,
            $this->httpIgnoredRoutes,
            $this->warnings,
            $this->controllerServices,
            $hasHttpPoints,
            $this->scheduledTasks,
            $this->scheduledTaskIntervals,
        );
    }
}
