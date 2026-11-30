<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Contracts;

final readonly class TusPart
{
    public const MAX_BYTES = 8_388_608;

    public function __construct(
        public string $company,
        public string $upload,
        public int $number,
        public int $offset,
        public int $size,
        public string $sha256,
    ) {
        if ($number < 1 || $offset < 0 || $size < 1 || $size > self::MAX_BYTES
            || preg_match('/\A[a-f0-9]{64}\z/', $sha256) !== 1) {
            throw new \InvalidArgumentException('Malformed Vault upload part.');
        }
    }

    public function objectKey(): string
    {
        return "tmp/uploads/{$this->company}/{$this->upload}/{$this->number}-{$this->sha256}";
    }

    public function endOffset(): int
    {
        return $this->offset + $this->size;
    }
}
