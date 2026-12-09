<?php

declare(strict_types=1);

namespace Msstc4Symfony\SloBundle\Test\Unit\Domain\ValueObject;

use InvalidArgumentException;
use Msstc4Symfony\SloBundle\Domain\ValueObject\StoppedAfter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class StoppedAfterTest extends TestCase
{
    /**
     * @return iterable<string, array{string, positive-int, string}>
     */
    public static function provideValid(): iterable
    {
        yield '30h' => ['30h', 1800, '30h'];
        yield '1440m' => ['1440m', 1440, '1d'];
        yield '90m' => ['90m', 90, '90m'];
        yield '1m' => ['1m', 1, '1m'];
        yield '400d' => ['400d', 576_000, '400d'];
        yield '24h' => ['24h', 1440, '1d'];
    }

    /**
     * @param positive-int $minutes
     */
    #[DataProvider('provideValid')]
    public function testValid(string $declared, int $minutes, string $canonical): void
    {
        $stoppedAfter = StoppedAfter::fromString($declared);

        self::assertSame($minutes, $stoppedAfter->minutes);
        self::assertSame($minutes * 60, $stoppedAfter->seconds());
        self::assertSame($canonical, $stoppedAfter->toString());
        self::assertSame($minutes, StoppedAfter::fromString($stoppedAfter->toString())->minutes);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideInvalid(): iterable
    {
        yield '401d' => ['401d', '/^Invalid stoppedAfter "401d": from 1m to 400d\.$/'];
        yield '0m' => ['0m', '/^Invalid stoppedAfter "0m": from 1m to 400d\.$/'];
        yield '0h' => ['0h', '/^Invalid stoppedAfter "0h": from 1m to 400d\.$/'];
        yield '0d' => ['0d', '/^Invalid stoppedAfter "0d": from 1m to 400d\.$/'];
        yield 'seconds' => ['90s', '/^Invalid stoppedAfter "90s": expected <int>m, <int>h or <int>d\.$/'];
        yield 'decimal' => ['1.5h', '/expected <int>m, <int>h or <int>d\.$/'];
        yield 'empty' => ['', '/^Invalid stoppedAfter "": expected /'];
        yield 'trailing newline' => ["30m\n", '/^Invalid stoppedAfter /'];
        yield 'too many digits' => ['9999999999m', '/^Invalid stoppedAfter /'];
    }

    #[DataProvider('provideInvalid')]
    public function testInvalid(string $declared, string $messagePattern): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches($messagePattern);
        StoppedAfter::fromString($declared);
    }

    /**
     * @return iterable<string, array{int, string}>
     */
    public static function provideFromSeconds(): iterable
    {
        yield 'rounds up' => [91, '2m'];
        yield 'exact minute' => [60, '1m'];
        yield 'one second' => [1, '1m'];
        yield '30 hours' => [108_000, '30h'];
        yield 'maximum' => [400 * 86_400, '400d'];
    }

    #[DataProvider('provideFromSeconds')]
    public function testFromSeconds(int $seconds, string $canonical): void
    {
        self::assertSame($canonical, StoppedAfter::fromSeconds($seconds)?->toString());
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function provideOutOfRangeSeconds(): iterable
    {
        yield 'above 400 days' => [400 * 86_400 + 1];
        yield 'zero' => [0];
        yield 'negative' => [-60];
    }

    #[DataProvider('provideOutOfRangeSeconds')]
    public function testFromSecondsOutOfRange(int $seconds): void
    {
        self::assertNull(StoppedAfter::fromSeconds($seconds));
    }

    public function testFromMinutes(): void
    {
        self::assertSame('2h', StoppedAfter::fromMinutes(120)->toString());
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function provideInvalidMinutes(): iterable
    {
        yield 'zero' => [0];
        yield 'above the maximum' => [576_001];
    }

    #[DataProvider('provideInvalidMinutes')]
    public function testFromMinutesRejectsOutOfRange(int $minutes): void
    {
        $this->expectException(InvalidArgumentException::class);
        StoppedAfter::fromMinutes($minutes);
    }
}
