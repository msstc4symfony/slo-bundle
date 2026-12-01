<?php

declare(strict_types=1);

namespace Msstc4Symfony\SloBundle\Test\Fixtures\Console;

use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleErrorEvent;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * Turns a thrown command into a success when enabled, as an application's own error handler may.
 */
final class ErrorExitCodeResetListener
{
    public bool $enabled = false;

    #[AsEventListener(event: ConsoleEvents::ERROR, priority: 0)]
    public function onError(ConsoleErrorEvent $event): void
    {
        if ($this->enabled) {
            $event->setExitCode(0);
        }
    }
}
