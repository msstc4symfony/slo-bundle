<?php

declare(strict_types=1);

namespace Msstc4Symfony\SloBundle\Application\Attribute;

use Attribute;
use Msstc4Symfony\SloBundle\Domain\Enum\StrategyPreference;

/**
 * `stoppedAfter` (scheduled tasks only): `<int>m|h|d`, from 1m to 400d; an alert fires when the task has not started
 * for that long. Omit it to derive the interval from the task's schedule; `false` switches the alert off.
 *
 * Holds raw declared values; validation happens in the discovery pass so all errors are collected together.
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD | Attribute::IS_REPEATABLE)]
final readonly class Slo
{
    /**
     * @param non-empty-list<ObjectiveAttributeInterface> $objectives
     * @param list<int|string>|null $badStatuses
     * @param list<int|string>|null $ineligibleStatuses
     */
    public function __construct(
        public string $name,
        public array $objectives,
        public ?string $window = null,
        public ?array $badStatuses = null,
        public ?array $ineligibleStatuses = null,
        public ?bool $expectedFailureIsGood = null,
        public ?bool $countAttempts = null,
        public StrategyPreference $strategy = StrategyPreference::Auto,
        public ?string $deadline = null,
        public string|false|null $stoppedAfter = null,
    ) {
    }
}
