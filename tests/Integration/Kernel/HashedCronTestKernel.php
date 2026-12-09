<?php

declare(strict_types=1);

namespace Msstc4Symfony\SloBundle\Test\Integration\Kernel;

use Msstc4Symfony\MetricsBundle\MetricsBundle;
use Msstc4Symfony\SloBundle\DependencyInjection\CompilerPass\Discovery\CommandName;
use Msstc4Symfony\SloBundle\DependencyInjection\CompilerPass\Discovery\ScheduleInterval;
use Msstc4Symfony\SloBundle\DependencyInjection\CompilerPass\Discovery\TaskMessageContext;
use Msstc4Symfony\SloBundle\SloBundle;
use Msstc4Symfony\SloBundle\Test\Fixtures\Scheduler\MidnightCommand;
use Msstc4Symfony\SloBundle\Test\Fixtures\Scheduler\MidnightTasks;
use Msstc4Symfony\SloBundle\Test\Integration\CallbackPass;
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
 * Hashed cron tasks of a command and a service; the parameter `test.derived_cron_triggers` holds the triggers the
 * stopped-after derivation builds from the same tags.
 */
final class HashedCronTestKernel extends Kernel
{
    use MicroKernelTrait;

    public const TRIGGERS = 'test.derived_cron_triggers';

    public static function cacheRoot(): string
    {
        return sys_get_temp_dir() . '/msstc4symfony-slo-bundle-hashed-cron-test-' . getmypid();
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
        $container->addCompilerPass(new CallbackPass(static function (ContainerBuilder $container): void {
            $triggers = [];
            foreach ($container->findTaggedServiceIds('scheduler.task') as $id => $tags) {
                foreach ($tags as $tag) {
                    $method = CommandName::tagMethod($tag);
                    $command = CommandName::resolve($container, $id, $method);
                    $expression = \is_array($tag) && \is_string($tag['expression'] ?? null) ? $tag['expression'] : '';
                    $triggers[] = (string) ScheduleInterval::cronTrigger($expression, TaskMessageContext::of($command, $id, $method, \is_array($tag) ? $tag : []));
                }
            }
            sort($triggers, SORT_STRING);
            $container->setParameter(self::TRIGGERS, $triggers);
        }), PassConfig::TYPE_BEFORE_OPTIMIZATION);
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
        $services->set(MidnightTasks::class);
        $services->set(MidnightCommand::class);
        // FrameworkBundle drops "clock" when symfony/clock is only a dev dependency of the root package, as it is here.
        $services->set('clock', NativeClock::class);
    }
}
