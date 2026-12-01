<?php

declare(strict_types=1);

namespace FlexCrm\Modules\KnowledgeRag\Infrastructure;

use FlexChassis\Runtime\ConnectionHygiene;
use FlexCrm\Modules\McpHub\Contracts\McpCallContext;
use Illuminate\Http\Client\Factory;
use RuntimeException;

final readonly class QueryEmbedding
{
    public function __construct(private Factory $http, private ConnectionHygiene $hygiene) {}

    public function encode(McpCallContext $context, string $text): ?string
    {
        $url = (string) config('knowkit.storage.local_embedding_url');
        if ($url === '') {
            return null;
        }

        $this->hygiene->assertIdle();
        if (!preg_match('/\A[a-f0-9]{64}\z/', (string) config('knowkit.storage.embedding_space_digest'))) {
            throw new RuntimeException('RAG embeddings require a pinned embedding space.');
        }
        $remaining = $context->deadline->remainingMs();
        if ($remaining < 1) {
            throw new RuntimeException('RAG embedding deadline expired.');
        }
        $vector = $this->http->timeout(min(2, $remaining / 1000))->connectTimeout(min(1, $remaining / 1000))
            ->withoutRedirecting()->post($url, ['input' => $text])->throw()->json('data.0.embedding');
        if (!is_array($vector) || !array_is_list($vector) || count($vector) !== 1024) {
            throw new RuntimeException('RAG requires a 1024-dimension embedding.');
        }
        $nonzero = false;
        foreach ($vector as $value) {
            if ((!is_int($value) && !is_float($value)) || !is_finite($value) || abs($value) > 65504) {
                throw new RuntimeException('Invalid RAG embedding coordinate.');
            }
            $nonzero = $nonzero || abs($value) >= 0.00000006;
        }
        if (!$nonzero) {
            throw new RuntimeException('RAG requires a nonzero embedding.');
        }

        return json_encode($vector, JSON_THROW_ON_ERROR);
    }
}
