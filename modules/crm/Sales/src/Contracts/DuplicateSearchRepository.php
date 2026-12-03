<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Contracts;

interface DuplicateSearchRepository
{
    /**
     * @param array<string, string> $probe
     * @return list<array{record: array<string, mixed>, score: int, signals: list<string>}>
     */
    public function search(RecordType $type, string $company, array $probe): array;
}
