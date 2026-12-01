<?php

declare(strict_types=1);

namespace FlexCrm\Modules\KnowledgeRag\Infrastructure;

use FlexCrm\Modules\McpHub\Contracts\McpCallContext;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Encryption\Encrypter;
use JsonException;
use stdClass;

final readonly class EvidenceTokens
{
    public function __construct(private Encrypter $encryption) {}

    public function issue(McpCallContext $context, stdClass $row): string
    {
        return $this->encryption->encrypt(json_encode([
            'type' => 'rag-evidence-v1', 'subject' => $this->subject($context), 'expires' => time() + 300,
            'chunk' => $row->chunk_id, 'source' => $row->source_id, 'epoch' => (int) $row->acl_epoch,
        ], JSON_THROW_ON_ERROR), false);
    }

    /** @return array{chunk: string, source: string, epoch: int}|null */
    public function open(McpCallContext $context, string $token): ?array
    {
        try {
            $data = json_decode($this->encryption->decrypt($token, false), true, flags: JSON_THROW_ON_ERROR);
        } catch (DecryptException|JsonException) {
            return null;
        }
        if (($data['type'] ?? null) !== 'rag-evidence-v1' || ($data['subject'] ?? null) !== $this->subject($context)
            || !is_int($data['expires'] ?? null) || $data['expires'] <= time()) {
            return null;
        }

        return ['chunk' => $data['chunk'], 'source' => $data['source'], 'epoch' => $data['epoch']];
    }

    /** @return list<string> */
    private function subject(McpCallContext $context): array
    {
        $id = $context->principal->identity;

        return [$id->accountId, $id->incarnation, $id->companyId, $id->actorId];
    }
}
