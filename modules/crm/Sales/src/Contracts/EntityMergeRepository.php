<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Contracts;

interface EntityMergeRepository
{
    /** @return array<string, array<string, mixed>> */
    public function lockPair(RecordType $type, string $company, string $survivorId, string $victimId): array;

    /** @return array<string, int> */
    public function previewLinks(RecordType $type, string $company, string $survivorId, string $victimId): array;

    /**
     * @param array<string, mixed> $survivor
     * @param array<string, mixed> $victim
     * @param array<string, mixed> $resolvedFields
     * @param array<string, 'survivor'|'victim'> $fieldSelection
     * @return int Survivor's new version
     */
    public function merge(
        RecordType $type,
        string $company,
        string $actor,
        array $survivor,
        array $victim,
        array $resolvedFields = [],
        array $fieldSelection = [],
    ): int;
}
