<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeCollab\Infrastructure\Persistence\Repositories;

use FlexCrm\Modules\OfficeCollab\Domain\Collaboration\DocumentDriveRepository;
use Illuminate\Database\DatabaseManager;

final readonly class PgCollaborationDocumentRepository implements DocumentDriveRepository
{
    public function __construct(private DatabaseManager $database) {}

    public function driveForNode(string $company, string $node): ?string
    {
        $drive = $this->database->connection('pgsql')->table('files.v_nodes')->useWritePdo()
            ->where('tenant_id', $company)->where('id', $node)->where('kind', 'document')
            ->whereNull('trashed_at')->value('drive_id');

        return is_string($drive) ? $drive : null;
    }

    public function commandBelongsTo(
        string $company,
        string $command,
        string $node,
        int $generation,
        string $subject,
        string $subjectType,
    ): bool {
        return $this->database->connection('pgsql')->table('files.v_collaboration_commands')->useWritePdo()
            ->where('tenant_id', $company)->where('id', $command)->where('resource_id', $node)
            ->where('generation', $generation)
            ->whereRaw("intent->>'principal_id' = ? AND intent->>'principal_type' = ?", [$subject, $subjectType])
            ->exists();
    }
}
