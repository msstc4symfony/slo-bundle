<?php

declare(strict_types=1);

namespace Msstc4Symfony\SloBundle\Test\Fixtures\MessageTask;

/**
 * A kernel service, so the failing mode lives only as long as the booted kernel of one test.
 */
final class FailureSwitch
{
    public bool $failing = false;
}
