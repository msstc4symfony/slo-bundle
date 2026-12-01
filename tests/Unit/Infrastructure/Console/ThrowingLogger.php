<?php

declare(strict_types=1);

namespace Msstc4Symfony\SloBundle\Test\Unit\Infrastructure\Console;

use Override;
use Psr\Log\AbstractLogger;
use RuntimeException;
use Stringable;

/**
 * Lets an exception escape the fail-open tracker, so the listener's own guard is what keeps the command safe.
 */
final class ThrowingLogger extends AbstractLogger
{
    public bool $throwing = true;

    /**
     * @param array<array-key, mixed> $context
     */
    #[Override]
    public function log(mixed $level, string|Stringable $message, array $context = []): void
    {
        if ($this->throwing) {
            throw new RuntimeException('logger down');
        }
    }
}
