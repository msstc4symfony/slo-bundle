<?php

declare(strict_types=1);

namespace Msstc4Symfony\SloBundle\Infrastructure\Scheduler;

use Msstc4Symfony\SloBundle\Application\Port\CatalogDiagnosticsInterface;
use Msstc4Symfony\SloBundle\Application\Port\ExpectedFailureClassifierInterface;
use Msstc4Symfony\SloBundle\Application\Port\ScheduledTaskRunOutcome;
use Msstc4Symfony\SloBundle\Application\ScheduledTask\ScheduledTaskRun;
use Msstc4Symfony\SloBundle\Application\ScheduledTask\ScheduledTaskRunTracker;
use Msstc4Symfony\SloBundle\Domain\ValueObject\PointId;
use Override;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Exception\RunCommandFailedException;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Stamp\SentToFailureTransportStamp;
use Symfony\Contracts\Service\ResetInterface;
use Throwable;
use WeakMap;

/**
 * Maps Messenger attempts onto ScheduledTaskRunTracker runs; EventClassifier drops runs the generated rules already
 * counted as unfinished. A run starts when the bus hands the message to its handlers
 * (ScheduledTaskRunMiddleware), so a message a worker listener refused, or a middleware skipped, is no run.
 * Fail-open: nothing leaves it.
 *
 * @internal
 */
final class ScheduledTaskRuns implements ResetInterface
{
    /**
     * Pending starts keyed by the message object, which Envelope::with() keeps.
     *
     * @var WeakMap<object, ScheduledTaskRun>
     */
    private WeakMap $pending;

    /**
     * Messages whose dispatch an outcome middleware is wrapping right now; nested dispatches of one object count.
     *
     * @var WeakMap<object, positive-int>
     */
    private WeakMap $observed;

    public function __construct(
        private readonly ScheduledTaskRunTracker $tracker,
        private readonly CatalogDiagnosticsInterface $diagnostics,
        private readonly ExpectedFailureClassifierInterface $classifier,
        private readonly LoggerInterface $logger,
        private readonly ScheduledTaskMessage $messages,
    ) {
        $this->pending = new WeakMap();
        $this->observed = new WeakMap();
    }

    /**
     * A replay from a failure transport is no run: it is no SLO event, and a replay that hangs must not count as an
     * unfinished run of the task.
     */
    public function start(Envelope $envelope): void
    {
        $point = null;
        try {
            $message = $envelope->getMessage();
            $point = $this->messages->pointOf($message);
            if (!$point instanceof PointId || $this->fromFailureTransport($envelope)) {
                return;
            }
            $run = $this->tracker->begin($point);
            if ($run instanceof ScheduledTaskRun) {
                $this->pending[$message] = $run;
            }
        } catch (Throwable $e) {
            $this->warn($point, $e);
        }
    }

    /**
     * True while a monitored task message is being handled.
     */
    public function hasRunInProgress(): bool
    {
        return \count($this->pending) > 0;
    }

    public function succeeded(object $message): void
    {
        try {
            $run = $this->take($message);
            if ($run instanceof ScheduledTaskRun) {
                $this->tracker->end($run, ScheduledTaskRunOutcome::Success);
            }
        } catch (Throwable $e) {
            $this->warn(null, $e);
        }
    }

    public function failed(object $message, Throwable $failure, bool $willRetry): void
    {
        try {
            $run = $this->take($message);
            if ($run instanceof ScheduledTaskRun) {
                $this->tracker->end($run, $willRetry ? ScheduledTaskRunOutcome::Retried : $this->classify($run->point, $failure));
            }
        } catch (Throwable $e) {
            $this->warn(null, $e);
        }
    }

    /**
     * ScheduledTaskOutcomeMiddleware wraps the whole dispatch of this message and reports its outcome.
     */
    public function observe(object $message): void
    {
        $this->observed[$message] = ($this->observed[$message] ?? 0) + 1;
    }

    public function release(object $message): void
    {
        $depth = ($this->observed[$message] ?? 1) - 1;
        if ($depth > 0) {
            $this->observed[$message] = $depth;
        } else {
            unset($this->observed[$message]);
        }
    }

    /**
     * False for a message handled where no outcome middleware wraps it, such as a DispatchAfterCurrentBusStamp
     * message, which the bus handles later by continuing the stack after `dispatch_after_current_bus`.
     */
    public function isObserved(object $message): bool
    {
        return isset($this->observed[$message]);
    }

    #[Override]
    public function reset(): void
    {
        $this->pending = new WeakMap();
        $this->observed = new WeakMap();
    }

    /**
     * FailedMessageProcessingMiddleware renames the last ReceivedStamp of a replay to the original transport, so a
     * replay is told by SentToFailureTransportStamp or by any receipt from a failure transport.
     */
    private function fromFailureTransport(Envelope $envelope): bool
    {
        if ($envelope->last(SentToFailureTransportStamp::class) instanceof SentToFailureTransportStamp) {
            return true;
        }
        $failureTransports = $this->diagnostics->failureTransports();
        foreach ($envelope->all(ReceivedStamp::class) as $received) {
            if ($received instanceof ReceivedStamp && \in_array($received->getTransportName(), $failureTransports, true)) {
                return true;
            }
        }

        return false;
    }

    private function take(object $message): ?ScheduledTaskRun
    {
        $run = $this->pending[$message] ?? null;
        unset($this->pending[$message]);

        return $run;
    }

    /**
     * A command task always fails as an error: RunCommandMessageHandler wraps whatever the command threw.
     */
    private function classify(PointId $point, Throwable $failure): ScheduledTaskRunOutcome
    {
        $failure = $failure instanceof HandlerFailedException ? ($failure->getPrevious() ?? $failure) : $failure;
        if ($failure instanceof RunCommandFailedException) {
            return ScheduledTaskRunOutcome::Error;
        }
        try {
            return $this->classifier->isExpectedFailure($failure) ? ScheduledTaskRunOutcome::ExpectedFailure : ScheduledTaskRunOutcome::Error;
        } catch (Throwable $e) {
            $this->logger->warning('Scheduled task exception could not be classified, it counts as an error.', ['task' => $point->id, 'exception' => $e]);

            return ScheduledTaskRunOutcome::Error;
        }
    }

    private function warn(?PointId $point, Throwable $e): void
    {
        $this->logger->warning(ScheduledTaskRunTracker::NOT_RECORDED, ['task' => $point?->id, 'exception' => $e]);
    }
}
