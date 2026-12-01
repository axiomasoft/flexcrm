<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Domain;

use InvalidArgumentException;
use Ramsey\Uuid\Uuid;

final readonly class VaulterPointer
{
    private function __construct(public string $nodeId, public string $revisionId, public string $blobRef) {}

    public static function parse(string $value): self
    {
        $parts = explode(':', $value);
        if (count($parts) !== 4 || $parts[0] !== 'vaulter'
            || strlen($parts[1]) !== 36 || !Uuid::isValid($parts[1])
            || strlen($parts[2]) !== 36 || !Uuid::isValid($parts[2])
            || preg_match('/\A[0-9a-f]{64}\z/', $parts[3]) !== 1) {
            throw new InvalidArgumentException('Malformed Vaulter pointer.');
        }

        return new self(strtolower($parts[1]), strtolower($parts[2]), $parts[3]);
    }

    public function value(): string
    {
        return "vaulter:{$this->nodeId}:{$this->revisionId}:{$this->blobRef}";
    }

    public function objectKey(string $accountId): string
    {
        return 'cas/'.str_replace('-', '', $accountId).'/'.substr($this->blobRef, 0, 2).'/'.$this->blobRef;
    }
}
