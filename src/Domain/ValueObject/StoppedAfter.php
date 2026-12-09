<?php

declare(strict_types=1);

namespace Msstc4Symfony\SloBundle\Domain\ValueObject;

use InvalidArgumentException;

/**
 * How long a scheduled task may go without starting before it counts as stopped.
 */
final readonly class StoppedAfter
{
    private const PATTERN = '/^([0-9]{1,9})([mhd])$/D';

    private const MAX_MINUTES = 576_000;

    private const MINUTES_PER_HOUR = 60;

    private const MINUTES_PER_DAY = 1440;

    /**
     * @param positive-int $minutes
     */
    private function __construct(public int $minutes)
    {
    }

    public static function fromString(string $value): self
    {
        if (preg_match(self::PATTERN, $value, $m) !== 1) {
            throw new InvalidArgumentException(\sprintf('Invalid stoppedAfter "%s": expected <int>m, <int>h or <int>d.', $value));
        }

        $minutes = (int) $m[1] * match ($m[2]) {
            'h' => self::MINUTES_PER_HOUR,
            'd' => self::MINUTES_PER_DAY,
            default => 1,
        };

        if ($minutes < 1 || $minutes > self::MAX_MINUTES) {
            throw new InvalidArgumentException(\sprintf('Invalid stoppedAfter "%s": from 1m to 400d.', $value));
        }

        return new self($minutes);
    }

    /**
     * Rounds up to a whole minute; null when the result is outside 1 minute to 400 days.
     */
    public static function fromSeconds(int $seconds): ?self
    {
        if ($seconds < 1) {
            return null;
        }

        $minutes = intdiv($seconds + 59, 60);

        return $minutes > self::MAX_MINUTES ? null : new self($minutes);
    }

    /**
     * @internal restores a compiled interval, not covered by semantic versioning
     */
    public static function fromMinutes(int $minutes): self
    {
        if ($minutes < 1 || $minutes > self::MAX_MINUTES) {
            throw new InvalidArgumentException(\sprintf('Invalid stoppedAfter %dm: from 1m to 400d.', $minutes));
        }

        return new self($minutes);
    }

    /**
     * @return positive-int
     */
    public function seconds(): int
    {
        return $this->minutes * 60;
    }

    /**
     * Largest exact unit, always a valid PromQL duration.
     *
     * @return non-empty-string
     */
    public function toString(): string
    {
        return match (true) {
            $this->minutes % self::MINUTES_PER_DAY === 0 => \sprintf('%dd', intdiv($this->minutes, self::MINUTES_PER_DAY)),
            $this->minutes % self::MINUTES_PER_HOUR === 0 => \sprintf('%dh', intdiv($this->minutes, self::MINUTES_PER_HOUR)),
            default => \sprintf('%dm', $this->minutes),
        };
    }
}
