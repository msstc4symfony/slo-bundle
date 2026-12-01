<?php

declare(strict_types=1);

namespace Msstc4Symfony\SloBundle\Test\Fixtures\Scheduler;

use Override;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Messenger\Transport\TransportInterface;

/**
 * An InMemoryTransport without ResetInterface.
 */
final readonly class DurableInMemoryTransport implements TransportInterface
{
    public function __construct(
        private InMemoryTransport $inner,
    ) {
    }

    /**
     * @return iterable<Envelope>
     */
    #[Override]
    public function get(): iterable
    {
        return $this->inner->get();
    }

    #[Override]
    public function ack(Envelope $envelope): void
    {
        $this->inner->ack($envelope);
    }

    #[Override]
    public function reject(Envelope $envelope): void
    {
        $this->inner->reject($envelope);
    }

    #[Override]
    public function send(Envelope $envelope): Envelope
    {
        return $this->inner->send($envelope);
    }
}
