<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Workspace;

/** Propose content only. The caller has verified company, project, node and write access. */
interface DocumentAssistant
{
    /** @return array{id: string, provider: string, tool: string, text?: string, rows?: int, columns?: int, headers?: list<string>} */
    public function propose(string $id, string $prompt, string $selection): array;
}
