<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates\Infrastructure\Persistence\Repositories;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\DocumentTemplates\Domain\Render\RenderClaim;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;
use LogicException;

final class PgRenderLegalHoldRecorder implements RenderLegalHoldRecorder
{
    public function place(Connection $db, ScopeContext $scope, RenderClaim $claim, string $revision): ?string
    {
        $policy = $claim->hold;
        if ($policy === null || !$policy->required) {
            return null;
        }
        if ($db->transactionLevel() < 1) {
            throw new LogicException('A rendered legal hold requires the revision transaction.');
        }
        $id = (string) Str::uuid7();
        $db->table('files.doc_legal_holds')->insert([
            'id' => $id, 'company_id' => $scope->scopeId, 'drive_id' => $claim->drive,
            'target_type' => 'file_revision', 'target_id' => $revision, 'basis_code' => $policy->vaultBasis(),
            'reporting_year' => $policy->reportingYear, 'retention_years' => $policy->retentionYears,
            'hold_until' => $policy->holdUntil?->format(DATE_ATOM), 'placed_by_user_id' => $scope->actorId,
            'case_reference' => 'document_render:'.$claim->id.':'.$policy->basisCode,
        ]);

        return $id;
    }
}
