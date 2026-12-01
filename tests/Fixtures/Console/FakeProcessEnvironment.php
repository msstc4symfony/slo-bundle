<?php

declare(strict_types=1);

namespace Msstc4Symfony\SloBundle\Test\Fixtures\Console;

use Msstc4Symfony\SloBundle\Application\Port\ProcessEnvironmentInterface;
use Override;

final class FakeProcessEnvironment implements ProcessEnvironmentInterface
{
    public static bool $terminal = false;

    #[Override]
    public function isCli(): bool
    {
        return true;
    }

    #[Override]
    public function stdinIsTerminal(): bool
    {
        return self::$terminal;
    }
}
