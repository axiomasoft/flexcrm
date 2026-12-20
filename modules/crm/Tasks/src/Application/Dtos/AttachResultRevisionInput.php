<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Dtos;

use Ramsey\Uuid\Uuid;

final readonly class AttachResultRevisionInput
{
    /** @param list<array{nodeId:string,revisionId:string}> $files */
    public function __construct(public array $files) {}

    public static function valid(mixed $files): bool
    {
        if (!is_array($files) || !array_is_list($files) || $files === [] || count($files) > 10) {
            return false;
        }
        $seen = [];
        foreach ($files as $file) {
            if (!is_array($file) || count($file) !== 2
                || !is_string($file['nodeId'] ?? null) || !is_string($file['revisionId'] ?? null)
                || !Uuid::isValid($file['nodeId']) || !Uuid::isValid($file['revisionId'])
                || strtolower($file['nodeId']) !== $file['nodeId'] || strtolower($file['revisionId']) !== $file['revisionId']) {
                return false;
            }
            $key = $file['nodeId'].'/'.$file['revisionId'];
            if (isset($seen[$key])) {
                return false;
            }
            $seen[$key] = true;
        }

        return true;
    }
}
