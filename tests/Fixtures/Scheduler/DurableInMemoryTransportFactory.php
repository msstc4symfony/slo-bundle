<?php

declare(strict_types=1);

namespace Msstc4Symfony\SloBundle\Test\Fixtures\Scheduler;

use Override;
use SensitiveParameter;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;
use Symfony\Component\Messenger\Transport\TransportFactoryInterface;

/**
 * "durable-in-memory://" keeps its queue when the worker resets services, as a real broker does; in-memory:// empties it.
 *
 * @implements TransportFactoryInterface<DurableInMemoryTransport>
 */
final class DurableInMemoryTransportFactory implements TransportFactoryInterface
{
    /**
     * @param array<array-key, mixed> $options
     */
    #[Override]
    public function createTransport(#[SensitiveParameter] string $dsn, #[SensitiveParameter] array $options, SerializerInterface $serializer): DurableInMemoryTransport
    {
        return new DurableInMemoryTransport(new InMemoryTransport());
    }

    /**
     * @param array<array-key, mixed> $options
     */
    #[Override]
    public function supports(#[SensitiveParameter] string $dsn, #[SensitiveParameter] array $options): bool
    {
        return str_starts_with($dsn, 'durable-in-memory://');
    }
}
