<?php

declare(strict_types=1);

namespace Msstc4Symfony\SloBundle\Test\Unit\Infrastructure\Prometheus;

use Msstc4Symfony\SloBundle\Application\Generation\BurnRatePolicy;
use Msstc4Symfony\SloBundle\Application\Generation\StoppedTaskAlert;
use Msstc4Symfony\SloBundle\Domain\Enum\PointType;
use Msstc4Symfony\SloBundle\Domain\ValueObject\PointId;
use Msstc4Symfony\SloBundle\Domain\ValueObject\SloName;
use Msstc4Symfony\SloBundle\Domain\ValueObject\StoppedAfter;
use Msstc4Symfony\SloBundle\Infrastructure\Prometheus\PromQlBuilder;
use Msstc4Symfony\SloBundle\Infrastructure\Prometheus\RuleGroupsBuilder;
use Msstc4Symfony\SloBundle\Infrastructure\Yaml\DeterministicYaml;
use Msstc4Symfony\SloBundle\Test\Unit\Application\Generation\GenerationFixture;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

final class RuleGroupsBuilderTest extends TestCase
{
    public function testStoppedTasksGetANotRunningGroupAfterTheOtherGroupsOfTheirSlo(): void
    {
        $catalog = GenerationFixture::catalog();
        $selector = GenerationFixture::input()->selector;
        $cleanup = PointId::of(PointType::ScheduledTask, GenerationFixture::CLEANUP_TASK);
        $partners = PointId::of(PointType::ScheduledTask, GenerationFixture::SYNC_PARTNERS_TASK);
        $builder = new RuleGroupsBuilder(new PromQlBuilder(), new BurnRatePolicy(), new DeterministicYaml());

        $document = Yaml::parse($builder->alertRules($selector, GenerationFixture::collector($catalog)->collect(), 6, [
            new StoppedTaskAlert(SloName::fromString('cleanup.run'), $cleanup, StoppedAfter::fromString('30h')),
            new StoppedTaskAlert(SloName::fromString('partners.sync'), $partners, StoppedAfter::fromString('90m')),
        ]));

        self::assertIsArray($document);
        self::assertIsArray($document['groups']);
        $groups = array_column($document['groups'], null, 'name');
        self::assertSame(
            ['slo-checkout.pay', 'slo-cleanup.run', 'slo-cleanup.run-not-running', 'slo-partners.sync', 'slo-partners.sync-not-running', 'slo-payment.process', 'slo-report.export'],
            array_keys($groups),
        );
        $summary = 'Scheduled task App\Task\CleanupTask::__invoke of SLO cleanup.run has not started for more than 30h';
        $labels = static fn (string $reason): array => ['application' => 'shop', 'reason' => $reason, 'severity' => 'ticket', 'slo' => 'cleanup.run', 'task' => GenerationFixture::CLEANUP_TASK];
        self::assertSame([
            'interval' => '1m',
            'name' => 'slo-cleanup.run-not-running',
            'rules' => [
                [
                    'alert' => 'SloScheduledTaskNotRunning',
                    'annotations' => ['summary' => $summary],
                    'expr' => (new PromQlBuilder())->notRunning($selector, $cleanup, StoppedAfter::fromString('30h')),
                    'labels' => $labels('stale'),
                ],
                [
                    'alert' => 'SloScheduledTaskNotRunning',
                    'annotations' => ['summary' => $summary],
                    'expr' => (new PromQlBuilder())->neverStarted($selector, $cleanup),
                    'for' => '30h',
                    'labels' => $labels('never_started'),
                ],
            ],
        ], $groups['slo-cleanup.run-not-running']);
        self::assertIsArray($groups['slo-partners.sync-not-running']);
        self::assertIsArray($groups['slo-partners.sync-not-running']['rules']);
        self::assertIsArray($groups['slo-partners.sync-not-running']['rules'][0]);
        self::assertIsString($groups['slo-partners.sync-not-running']['rules'][0]['expr']);
        self::assertStringContainsString('> 5400', $groups['slo-partners.sync-not-running']['rules'][0]['expr']);
        self::assertIsArray($groups['slo-partners.sync-not-running']['rules'][1]);
        self::assertSame('90m', $groups['slo-partners.sync-not-running']['rules'][1]['for']);
        self::assertIsString($groups['slo-partners.sync-not-running']['rules'][1]['expr']);
        self::assertStringStartsWith('absent(', $groups['slo-partners.sync-not-running']['rules'][1]['expr']);
    }

    public function testNoStoppedTasksLeaveTheAlertsUnchanged(): void
    {
        $catalog = GenerationFixture::catalog();
        $selector = GenerationFixture::input()->selector;
        $objectives = GenerationFixture::collector($catalog)->collect();
        $builder = new RuleGroupsBuilder(new PromQlBuilder(), new BurnRatePolicy(), new DeterministicYaml());

        self::assertSame($builder->alertRules($selector, $objectives, null), $builder->alertRules($selector, $objectives, null, []));
        self::assertStringNotContainsString('not-running', $builder->alertRules($selector, $objectives, null));
    }

    public function testAMessageTaskLabelKeepsItsBackslashesInEveryGeneratedRule(): void
    {
        $output = GenerationFixture::action(GenerationFixture::messageTaskCatalog())(GenerationFixture::input());
        $files = [];
        foreach ($output->files->files as $file) {
            $files[$file->relativePath] = $file->contents;
        }
        $gauge = 'symfony_slo_scheduled_task_last_started_timestamp_seconds{application="shop",component=~"web|worker",task="message:App\\\\Message\\\\SyncPrices"}';

        $notRunning = $this->rulesByGroup($files['prometheus/slo-alerts.rules.yml'] ?? '')['slo-prices.sync-not-running'] ?? [];
        self::assertSame(['time() - max(' . $gauge . ') > 108000', 'absent(' . $gauge . ')'], array_column($notRunning, 'expr'));
        foreach ($notRunning as $rule) {
            self::assertIsArray($rule['labels']);
            self::assertSame('message:App\Message\SyncPrices', $rule['labels']['task']);
        }

        $taskSelectors = [];
        foreach ($this->rulesByGroup($files['prometheus/slo-recording.rules.yml'] ?? '') as $rules) {
            foreach ($rules as $rule) {
                self::assertIsString($rule['expr']);
                preg_match_all('/task=~?"(?:[^"\\\\]|\\\\.)*"/', $rule['expr'], $m);
                $taskSelectors = [...$taskSelectors, ...$m[0]];
            }
        }
        self::assertNotSame([], $taskSelectors);
        self::assertSame(['task="message:App\\\\Message\\\\SyncPrices"'], array_values(array_unique($taskSelectors)));
    }

    /**
     * @return array<string, list<array<array-key, mixed>>>
     */
    private function rulesByGroup(string $yaml): array
    {
        $document = Yaml::parse($yaml);
        self::assertIsArray($document);
        self::assertIsArray($document['groups']);
        $groups = [];
        foreach ($document['groups'] as $group) {
            self::assertIsArray($group);
            self::assertIsString($group['name']);
            self::assertIsArray($group['rules']);
            $rules = [];
            foreach ($group['rules'] as $rule) {
                self::assertIsArray($rule);
                $rules[] = $rule;
            }
            $groups[$group['name']] = $rules;
        }

        return $groups;
    }
}
