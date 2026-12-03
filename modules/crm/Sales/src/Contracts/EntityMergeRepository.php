<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Contracts;

interface EntityMergeRepository
{
    /** @return array<string, array<string, mixed>> */
    public function lockPair(RecordType $type, string $company, string $survivorId, string $victimId): array;

    /**
     * @param array<string, mixed> $survivor
     * @param array<string, mixed> $victim
     * @return int Survivor's new version
     */
    public function merge(RecordType $type, string $company, string $actor, array $survivor, array $victim): int;
}
