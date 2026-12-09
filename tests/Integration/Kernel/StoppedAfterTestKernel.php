<?php

declare(strict_types=1);

namespace Msstc4Symfony\SloBundle\Test\Integration\Kernel;

use Msstc4Symfony\MetricsBundle\MetricsBundle;
use Msstc4Symfony\SloBundle\SloBundle;
use Msstc4Symfony\SloBundle\Test\Fixtures\Scheduler\ArchiveCommand;
use Msstc4Symfony\SloBundle\Test\Fixtures\Scheduler\DigestTask;
use Msstc4Symfony\SloBundle\Test\Fixtures\Scheduler\ExportCommand;
use Msstc4Symfony\SloBundle\Test\Fixtures\Scheduler\FeedPollTask;
use Msstc4Symfony\SloBundle\Test\Integration\MakeBundleServicesPublicPass;
use Override;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Bundle\MonologBundle\MonologBundle;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel;

/**
 * Scheduler tasks and plain console commands whose stopped-after interval is derived, declared or missing.
 */
final class StoppedAfterTestKernel extends Kernel
{
    use MicroKernelTrait;

    public static function cacheRoot(): string
    {
        return sys_get_temp_dir() . '/msstc4symfony-slo-bundle-stopped-after-test-' . getmypid();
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

    #[Override]
    protected function build(ContainerBuilder $container): void
    {
        $container->addCompilerPass(new MakeBundleServicesPublicPass(), PassConfig::TYPE_BEFORE_REMOVING);
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', [
            'secret' => 'test',
            'http_method_override' => false,
            'test' => true,
            'router' => ['utf8' => true],
            'php_errors' => ['log' => false],
            'messenger' => ['transports' => ['async' => 'in-memory://']],
            'scheduler' => true,
        ]);
        $container->extension('monolog', ['handlers' => ['main' => ['type' => 'null']]]);
        $container->extension('msstc4symfony_metrics', [
            'storage' => ['dsn' => 'inmemory://'],
            'application_name' => 'test',
            'component_name' => 'test',
        ]);

        $services = $container->services()->defaults()->autowire()->autoconfigure();
        $services->set(DigestTask::class);
        $services->set(FeedPollTask::class);
        $services->set(ArchiveCommand::class);
        $services->set(ExportCommand::class);
        // FrameworkBundle drops "clock" when symfony/clock is only a dev dependency of the root package, as it is here.
        $services->set('clock', NativeClock::class);
    }
}
