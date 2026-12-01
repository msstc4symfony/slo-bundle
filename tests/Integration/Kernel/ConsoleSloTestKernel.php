<?php

declare(strict_types=1);

namespace Msstc4Symfony\SloBundle\Test\Integration\Kernel;

use Msstc4Symfony\MetricsBundle\MetricsBundle;
use Msstc4Symfony\SloBundle\Infrastructure\Console\ProcessEnvironmentInterface;
use Msstc4Symfony\SloBundle\SloBundle;
use Msstc4Symfony\SloBundle\Test\Fixtures\Console\CloseDayCommand;
use Msstc4Symfony\SloBundle\Test\Fixtures\Console\ErrorExitCodeResetListener;
use Msstc4Symfony\SloBundle\Test\Fixtures\Console\FakeProcessEnvironment;
use Msstc4Symfony\SloBundle\Test\Fixtures\Console\RunTaskCommand;
use Override;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Bundle\MonologBundle\MonologBundle;
use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel;

/**
 * Console commands with #[Slo] run through Application::run(); RunCommandMessage is handled inline on a sync transport.
 */
final class ConsoleSloTestKernel extends Kernel
{
    use MicroKernelTrait;

    public static function cacheRoot(): string
    {
        return sys_get_temp_dir() . '/msstc4symfony-slo-bundle-console-slo-test-' . getmypid();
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
        $container->extension('framework', [
            'secret' => 'test',
            'http_method_override' => false,
            'test' => true,
            'router' => ['utf8' => true],
            'php_errors' => ['log' => false],
            'messenger' => [
                'transports' => ['sync' => 'sync://'],
                'routing' => [RunCommandMessage::class => 'sync'],
            ],
        ]);
        $container->extension('monolog', ['handlers' => ['main' => ['type' => 'null']]]);
        $container->extension('msstc4symfony_metrics', [
            'storage' => ['dsn' => 'inmemory://'],
            'application_name' => 'test',
            'component_name' => 'test',
        ]);

        $services = $container->services()->defaults()->autowire()->autoconfigure();
        $services->set(CloseDayCommand::class);
        $services->set(RunTaskCommand::class);
        $services->set(FakeProcessEnvironment::class)->public();
        $services->set(ErrorExitCodeResetListener::class)->public();
        $services->alias(ProcessEnvironmentInterface::class, FakeProcessEnvironment::class);
    }
}
