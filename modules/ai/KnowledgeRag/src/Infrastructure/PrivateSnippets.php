<?php

declare(strict_types=1);

namespace FlexCrm\Modules\KnowledgeRag\Infrastructure;

use FlexCrm\Modules\KnowledgeRag\Application\Snippets;
use KnowKit\Adapter\LocalBlob\PrivateFilesystem;
use KnowKit\Domain\DomainFailure;
use stdClass;

final class PrivateSnippets implements Snippets
{
    public function read(stdClass $candidate, bool $catalog = false): ?string
    {
        $root = (string) config('knowkit.storage.'.($catalog ? 'catalog_blob_root' : 'tenant_blob_root'));
        $length = (int) $candidate->byte_length;
        $prefix = "{$candidate->tenant_id}/{$candidate->source_id}/sha256/{$candidate->digest}/";
        if ($root === '' || $length < 1 || $length > 65_536 || !is_string($candidate->storage_key)
            || !str_starts_with($candidate->storage_key, $prefix)) {
            return null;
        }
        try {
            $handle = (new PrivateFilesystem($root))->open($candidate->storage_key);
            try {
                $text = stream_get_contents($handle, $length + 1);
            } finally {
                fclose($handle);
            }
        } catch (DomainFailure) {
            return null;
        }

        return is_string($text) && strlen($text) === $length && mb_check_encoding($text, 'UTF-8')
            && hash_equals($candidate->digest, hash('sha256', $text)) ? mb_substr($text, 0, 2000) : null;
    }
}
