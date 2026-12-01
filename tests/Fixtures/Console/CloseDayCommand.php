<?php

declare(strict_types=1);

namespace Msstc4Symfony\SloBundle\Test\Fixtures\Console;

use Msstc4Symfony\SloBundle\Application\Attribute\Availability;
use Msstc4Symfony\SloBundle\Application\Attribute\Slo;
use Override;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand('app:close-day')]
#[Slo('day.close', [new Availability(99.5)], deadline: '10m')]
final class CloseDayCommand extends Command
{
    #[Override]
    protected function configure(): void
    {
        $this->addOption('fail', null, InputOption::VALUE_NONE);
        $this->addOption('throw', null, InputOption::VALUE_NONE);
    }

    #[Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if ($input->getOption('throw') === true) {
            throw new RuntimeException('day close failed');
        }

        return $input->getOption('fail') === true ? Command::FAILURE : Command::SUCCESS;
    }
}
