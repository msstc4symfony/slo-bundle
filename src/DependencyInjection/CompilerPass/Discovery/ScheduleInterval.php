<?php

declare(strict_types=1);

namespace Msstc4Symfony\SloBundle\DependencyInjection\CompilerPass\Discovery;

use Cron\CronExpression;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Msstc4Symfony\SloBundle\Domain\ValueObject\StoppedAfter;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Trigger\PeriodicalTrigger;
use Symfony\Component\Scheduler\Trigger\TriggerInterface;
use Throwable;

/**
 * Derives the stopped-after interval of one `scheduler.task` tag: its longest gap between consecutive runs, plus
 * jitter and grace. The walk starts at a fixed date so the container compiles reproducibly.
 *
 * @internal
 */
final class ScheduleInterval
{
    private const REFERENCE = '2026-01-01T00:00:00Z';

    private const DST_UNTIL = '2030-01-01T00:00:00Z';

    // Four years plus a day, so a leap-day expression meets its matching day.
    private const WALKED_DAYS = 1462;

    // The weekday calendar repeats only every 28 years.
    private const WALKED_DAYS_BY_WEEKDAY = 10_227;

    // Beyond this the interval exceeds 400 days whatever the grace, so the walk can stop.
    private const MAX_GAP = 320 * 86_400;

    private const DAY = 86_400;

    private const MIN_GRACE = 300;

    private const DST_GRACE = 3600;

    private function __construct()
    {
    }

    /**
     * Never throws: any failure (unparsable expression, unknown timezone) yields null.
     *
     * @param array<array-key, mixed> $tag attributes of the `scheduler.task` tag
     * @param string $context the message string RecurringMessage::cron() hashes with
     */
    public static function of(array $tag, string $context): ?StoppedAfter
    {
        try {
            $gap = match ($tag['trigger'] ?? null) {
                'every' => self::periodicGap($tag),
                'cron' => self::cronGap($tag, $context),
                default => null,
            };
            $jitter = $tag['jitter'] ?? 0;
            $timezone = $tag['timezone'] ?? 'UTC';
            if ($gap === null || !\is_int($jitter) || !\is_string($timezone)) {
                return null;
            }

            return StoppedAfter::fromSeconds($gap + $jitter + max(intdiv($gap, 4), self::MIN_GRACE) + self::dstGrace($timezone));
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param array<array-key, mixed> $tag
     *
     * @return positive-int|null
     */
    private static function periodicGap(array $tag): ?int
    {
        $frequency = $tag['frequency'] ?? null;
        $from = $tag['from'] ?? self::REFERENCE;
        if (($tag['until'] ?? null) !== null || !class_exists(PeriodicalTrigger::class) || (!\is_int($frequency) && !\is_string($frequency)) || !\is_string($from)) {
            return null;
        }

        $trigger = new PeriodicalTrigger($frequency, $from);
        $first = $trigger->getNextRunDate(new DateTimeImmutable(self::REFERENCE));
        $second = $first instanceof DateTimeImmutable ? $trigger->getNextRunDate($first) : null;

        return $second instanceof DateTimeImmutable ? self::positive((int) ceil(self::seconds($second) - self::seconds($first))) : null;
    }

    /**
     * Minutes and hours of a cron do not depend on the date, so every matching day has the runs of the first one.
     *
     * @param array<array-key, mixed> $tag
     *
     * @return positive-int|null
     */
    private static function cronGap(array $tag, string $context): ?int
    {
        $expression = $tag['expression'] ?? null;
        if (!\is_string($expression) || !class_exists(CronExpression::class) || !class_exists(RecurringMessage::class)) {
            return null;
        }

        // Going through RecurringMessage resolves hashed expressions exactly as the installed Symfony line does.
        $trigger = RecurringMessage::cron($expression, new ScheduleContext($context), 'UTC')->getTrigger();
        $day = new DateTimeImmutable(self::REFERENCE);
        $end = $day->modify(\sprintf('+%d days', self::walkedDays((string) $trigger)));
        $offsets = [];
        $previousDay = null;
        $matchingDays = 0;
        $gap = 0;

        while ($day < $end) {
            $run = $trigger->getNextRunDate($day->modify('-1 second'));
            if (!$run instanceof DateTimeImmutable || $run >= $end) {
                break;
            }
            $day = $run->setTimezone(new DateTimeZone('UTC'))->setTime(0, 0);
            if ($offsets === []) {
                $offsets = self::inDayOffsets($trigger, $run, $day);
                $gap = self::largestStep($offsets);
            }
            if ($previousDay instanceof DateTimeImmutable) {
                $gap = max($gap, $day->getTimestamp() + $offsets[0] - $previousDay->getTimestamp() - $offsets[\count($offsets) - 1]);
            }
            if ($gap > self::MAX_GAP) {
                return null;
            }
            $previousDay = $day;
            $matchingDays++;
            $day = $day->modify('+1 day');
        }

        return \count($offsets) * $matchingDays < 2 ? null : self::positive($gap);
    }

    private static function walkedDays(string $expression): int
    {
        $fields = preg_split('/\s+/', trim($expression));
        if ($fields === false || \count($fields) !== 5) {
            return self::WALKED_DAYS;
        }

        $any = ['*', '?'];
        if (\in_array($fields[4], $any, true)) {
            return str_contains(strtoupper($fields[2]), 'W') ? self::WALKED_DAYS_BY_WEEKDAY : self::WALKED_DAYS;
        }

        // Plain weekdays in every month repeat weekly; the 4-year walk sees every gap.
        $weekly = \in_array($fields[2], $any, true) && \in_array($fields[3], $any, true) && preg_match('/[#L]/i', $fields[4]) !== 1;

        return $weekly ? self::WALKED_DAYS : self::WALKED_DAYS_BY_WEEKDAY;
    }

    /**
     * @return non-empty-list<int> seconds since the start of the day, ascending
     */
    private static function inDayOffsets(TriggerInterface $trigger, DateTimeImmutable $first, DateTimeImmutable $day): array
    {
        $dayEnd = $day->getTimestamp() + self::DAY;
        $offsets = [$first->getTimestamp() - $day->getTimestamp()];
        $run = $trigger->getNextRunDate($first);
        while ($run instanceof DateTimeImmutable && $run->getTimestamp() < $dayEnd) {
            $offsets[] = $run->getTimestamp() - $day->getTimestamp();
            $run = $trigger->getNextRunDate($run);
        }

        return $offsets;
    }

    /**
     * @param non-empty-list<int> $offsets
     */
    private static function largestStep(array $offsets): int
    {
        $largest = 0;
        for ($i = 1, $n = \count($offsets); $i < $n; $i++) {
            $largest = max($largest, $offsets[$i] - $offsets[$i - 1]);
        }

        return $largest;
    }

    private static function dstGrace(string $timezone): int
    {
        $transitions = (new DateTimeZone($timezone))->getTransitions(
            (new DateTimeImmutable(self::REFERENCE))->getTimestamp(),
            (new DateTimeImmutable(self::DST_UNTIL))->getTimestamp(),
        );

        return \is_array($transitions) && \count($transitions) > 1 ? self::DST_GRACE : 0;
    }

    private static function seconds(DateTimeInterface $date): float
    {
        return (float) $date->format('U.u');
    }

    /**
     * @return positive-int|null
     */
    private static function positive(int $seconds): ?int
    {
        return $seconds > 0 ? $seconds : null;
    }
}
