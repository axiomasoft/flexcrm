<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter;

use RuntimeException;

final class NodeDeletionBlockedException extends RuntimeException
{
    private function __construct(string $message)
    {
        parent::__construct($message);
    }

    public static function forOperation(string $operation, string $reason): self
    {
        return new self(sprintf('Deletion [%s] blocked: %s', $operation, $reason));
    }

    public function httpStatus(): int
    {
        return 423;
    }

    public function problemCode(): string
    {
        return 'node_deletion_blocked';
    }
}
