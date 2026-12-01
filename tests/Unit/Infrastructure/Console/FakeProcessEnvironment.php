<?php

declare(strict_types=1);

namespace Msstc4Symfony\SloBundle\Test\Unit\Infrastructure\Console;

use Msstc4Symfony\SloBundle\Application\Port\ProcessEnvironmentInterface;
use Override;

final class FakeProcessEnvironment implements ProcessEnvironmentInterface
{
    public function __construct(public bool $cli = true, public bool $terminal = false)
    {
    }

    #[Override]
    public function isCli(): bool
    {
        return $this->cli;
    }

    #[Override]
    public function stdinIsTerminal(): bool
    {
        return $this->terminal;
    }
}
