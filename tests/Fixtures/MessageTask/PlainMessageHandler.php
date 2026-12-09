<?php

declare(strict_types=1);

namespace Msstc4Symfony\SloBundle\Test\Fixtures\MessageTask;

use Msstc4Symfony\SloBundle\Application\Attribute\Availability;
use Msstc4Symfony\SloBundle\Application\Attribute\Slo;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final class PlainMessageHandler
{
    #[Slo(name: 'plain-message', objectives: [new Availability(99.0)])]
    public function __invoke(PlainMessage $message): string
    {
        return $message::class;
    }
}
