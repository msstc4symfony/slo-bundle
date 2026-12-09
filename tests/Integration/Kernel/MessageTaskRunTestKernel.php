<?php

declare(strict_types=1);

namespace Msstc4Symfony\SloBundle\Test\Integration\Kernel;

use Msstc4Symfony\MetricsBundle\MetricsBundle;
use Msstc4Symfony\SloBundle\Infrastructure\Console\ProcessEnvironmentInterface;
use Msstc4Symfony\SloBundle\SloBundle;
use Msstc4Symfony\SloBundle\Test\Fixtures\Console\FakeProcessEnvironment;
use Msstc4Symfony\SloBundle\Test\Fixtures\MessageTask\FailureSwitch;
use Msstc4Symfony\SloBundle\Test\Fixtures\MessageTask\PlainMessage;
use Msstc4Symfony\SloBundle\Test\Fixtures\MessageTask\PlainMessageHandler;
use Msstc4Symfony\SloBundle\Test\Fixtures\MessageTask\ReportsSchedule;
use Msstc4Symfony\SloBundle\Test\Fixtures\MessageTask\SyncPrices;
use Msstc4Symfony\SloBundle\Test\Fixtures\MessageTask\SyncPricesHandler;
use Msstc4Symfony\SloBundle\Test\Fixtures\Scheduler\SyncPartnersCommand;
use Override;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Bundle\MonologBundle\MonologBundle;
use Symfony\Component\Clock\Clock;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Scheduler\Schedule;

/**
 * Marked messages handled by a worker or inline, without retries. The hand-built "reports" schedule is added only when
 * symfony/scheduler is installed: marked messages are measured without it.
 */
final class MessageTaskRunTestKernel extends Kernel
{
    use MicroKernelTrait;

    public const ASYNC = 'async';

    public const SYNC = 'sync';

    public static function cacheRoot(): string
    {
        return sys_get_temp_dir() . '/msstc4symfony-slo-bundle-message-task-run-test-' . getmypid();
    }

    #[Override]
    public function registerBundles(): iterable
    {
        return [new FrameworkBundle(), new MonologBundle(), new MetricsBundle(), new SloBundle()];
    }

    #[Override]
    public function getCacheDir(): string
    {
        return self::cacheRoot() . '/cache/' . $this->environment;
    }

    #[Override]
    public function getLogDir(): string
    {
        return self::cacheRoot() . '/log';
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        $scheduler = class_exists(Schedule::class);
        $framework = [
            'secret' => 'test',
            'http_method_override' => false,
            'test' => true,
            'router' => ['utf8' => true],
            'php_errors' => ['log' => false],
            'messenger' => [
                'transports' => [
                    self::ASYNC => ['dsn' => 'in-memory://', 'retry_strategy' => ['max_retries' => 0]],
                    self::SYNC => 'sync://',
                ],
                'routing' => [SyncPrices::class => self::ASYNC, PlainMessage::class => self::ASYNC],
            ],
        ];
        // Even "false" is rejected when the scheduler extension is absent.
        if ($scheduler) {
            $framework['scheduler'] = true;
        }
        $container->extension('framework', $framework);
        $container->extension('monolog', ['handlers' => ['main' => ['type' => 'null']]]);
        $container->extension('msstc4symfony_metrics', [
            'storage' => ['dsn' => 'inmemory://'],
            'application_name' => 'test',
            'component_name' => 'test',
        ]);

        $services = $container->services()->defaults()->autowire()->autoconfigure();
        $services->set(FailureSwitch::class)->public();
        $services->set(SyncPricesHandler::class);
        $services->set(PlainMessageHandler::class);
        $services->set(SyncPartnersCommand::class);
        // A bin/console process run by cron: the console listener measures top-level commands.
        $services->set(FakeProcessEnvironment::class);
        $services->alias(ProcessEnvironmentInterface::class, FakeProcessEnvironment::class);
        if ($scheduler) {
            $services->set(ReportsSchedule::class);
            // FrameworkBundle drops "clock" when symfony/clock is only a dev dependency of the root package, as it is here.
            $services->set('clock', Clock::class)->autowire(false);
        }
    }
}
