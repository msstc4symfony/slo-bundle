<?php

declare(strict_types=1);

namespace Msstc4Symfony\SloBundle\Infrastructure\Console;

use Msstc4Symfony\SloBundle\Application\Discovery\ScheduledTaskPoint;
use Msstc4Symfony\SloBundle\Application\Port\ScheduledTaskRunOutcome;
use Msstc4Symfony\SloBundle\Application\ScheduledTask\ScheduledTaskRun;
use Msstc4Symfony\SloBundle\Application\ScheduledTask\ScheduledTaskRunTracker;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Event\ConsoleTerminateEvent;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Throwable;

/**
 * Measures the top-level command of a bin/console process without a terminal on stdin (cron, systemd timer, CI)
 * as a scheduled-task run. Nested commands (Application::doRun() from a command) keep a frame but are never runs.
 * Listens last, so a command another listener disabled is no run and a rewritten exit code is the one recorded.
 * No run inside an HTTP request: app servers with the CLI SAPI (RoadRunner, Swoole, ReactPHP) may run a sync
 * RunCommandMessage there, which the Messenger path already measures.
 * Deliberately not reset: a worker resets services after each message, which would drop the outer messenger:consume
 * frame; TERMINATE balances the stack, and a leaked frame only suppresses measurement.
 *
 * @internal
 */
final class ConsoleCommandRunListener
{
    /** @var list<ConsoleCommandFrame> */
    private array $frames = [];

    public function __construct(
        private readonly ScheduledTaskRunTracker $tracker,
        private readonly ProcessEnvironmentInterface $environment,
        private readonly LoggerInterface $logger,
        private readonly ?RequestStack $requests = null,
    ) {
    }

    #[AsEventListener(event: ConsoleEvents::COMMAND, priority: -2048)]
    public function onCommand(ConsoleCommandEvent $event): void
    {
        $command = $event->getCommand();
        $run = null;
        try {
            $run = $this->frames === [] ? $this->begin($event, $command) : null;
        } catch (Throwable $e) {
            $this->logger->warning(ScheduledTaskRunTracker::NOT_RECORDED, ['command' => $command?->getName(), 'exception' => $e]);
        }
        $this->frames[] = new ConsoleCommandFrame($command, $run);
    }

    #[AsEventListener(event: ConsoleEvents::TERMINATE, priority: -2048)]
    public function onTerminate(ConsoleTerminateEvent $event): void
    {
        $top = array_key_last($this->frames);
        if ($top === null || $this->frames[$top]->command !== $event->getCommand()) {
            return;
        }
        $run = $this->frames[$top]->run;
        array_pop($this->frames);
        if (!$run instanceof ScheduledTaskRun) {
            return;
        }
        try {
            $this->tracker->end($run, $event->getExitCode() === Command::SUCCESS ? ScheduledTaskRunOutcome::Success : ScheduledTaskRunOutcome::Error);
        } catch (Throwable $e) {
            $this->logger->warning(ScheduledTaskRunTracker::NOT_RECORDED, ['task' => $run->point->id, 'exception' => $e]);
        }
    }

    private function begin(ConsoleCommandEvent $event, ?Command $command): ?ScheduledTaskRun
    {
        $name = $command?->getName();
        if ($name === null || $name === '' || !$event->commandShouldRun()
            || !$this->environment->isCli() || $this->environment->stdinIsTerminal()
            || $this->requests?->getMainRequest() instanceof Request) {
            return null;
        }

        return $this->tracker->begin(ScheduledTaskPoint::forCommand($name));
    }
}
