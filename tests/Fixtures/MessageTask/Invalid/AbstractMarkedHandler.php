<?php

declare(strict_types=1);

namespace Msstc4Symfony\SloBundle\Test\Fixtures\MessageTask\Invalid;

final class AbstractMarkedHandler
{
    public function __invoke(AbstractMarked $message): string
    {
        return $message::class;
    }
}
