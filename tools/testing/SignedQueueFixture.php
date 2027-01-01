<?php

declare(strict_types=1);

namespace FlexCrm\Tools\Testing;

use Flex\Runtime\ConnectionHygiene;
use Flex\Runtime\FileSecrets;
use Flex\Runtime\QueueRegistry;
use Illuminate\Contracts\Queue\Factory as QueueFactory;
use LogicException;

/** Exercise the real signed envelope and worker boundary without opening a broker connection. */
final class SignedQueueFixture
{
    public static function synchronous(string $secretDirectory, ConnectionHygiene $hygiene): QueueRegistry
    {
        $queues = new class implements QueueFactory {
            public function connection($name = null): never
            {
                throw new LogicException('A synchronous queue must not open a broker connection.');
            }
        };

        return new QueueRegistry(
            new FileSecrets($secretDirectory),
            $hygiene,
            $queues,
            allowedQueues: ['test:default'],
            synchronous: true,
            defaultQueue: 'test:default',
        );
    }
}
