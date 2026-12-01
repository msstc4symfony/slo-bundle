<?php

declare(strict_types=1);

namespace Msstc4Symfony\SloBundle\Infrastructure\Console;

use Msstc4Symfony\SloBundle\Application\Port\ProcessEnvironmentInterface;
use Override;

/**
 * @internal
 */
final readonly class PhpProcessEnvironment implements ProcessEnvironmentInterface
{
    #[Override]
    public function isCli(): bool
    {
        return \PHP_SAPI === 'cli' || \PHP_SAPI === 'phpdbg';
    }

    #[Override]
    public function stdinIsTerminal(): bool
    {
        return \defined('STDIN') && stream_isatty(STDIN);
    }
}
