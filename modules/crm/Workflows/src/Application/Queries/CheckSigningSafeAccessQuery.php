<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Application\Queries;

use FlexCrm\Modules\Organization\Contracts\AccessProof;
use Illuminate\Database\ConnectionInterface;

/**
 * Evaluates batch signing safe access strictly within the active company and exact envelope binding.
 * Never returns denial reasons or hidden metadata.
 */
final readonly class CheckSigningSafeAccessQuery
{
    private const array ACTION_PERMISSIONS = [
        'read' => 'files.signing.safe.view',
        'verify' => 'files.signing.safe.verify',
        'download' => 'files.signing.safe.download',
    ];

    /**
     * @param list<array{
     *   checkRef: string,
     *   sourceRef: array{nodeId: string, revisionKind: 'file'|'document', revisionId: string},
     *   sourceDigest: string,
     *   envelopeRef?: string,
     *   partyId?: string
     * }> $checks
     * @return list<array{checkRef: string, allowed: bool}>
     */
    #[\NoDiscard]
    public function evaluate(
        ConnectionInterface $db,
        AccessProof $proof,
        string $action,
        array $checks,
    ): array {
        $permission = self::ACTION_PERMISSIONS[$action] ?? null;
        $hasActionCap = $permission !== null && $proof->allows($permission);
        $companyWideReader = in_array($action, ['read', 'verify'], true) && $proof->allows('audit.log.view');
        $companyId = $proof->companyId();
        $actorId = $proof->actorId();

        $results = [];
        foreach ($checks as $item) {
            if (!$hasActionCap) {
                $results[] = ['checkRef' => $item['checkRef'], 'allowed' => false];
                continue;
            }

            $query = $db->table('workflows.signing_envelopes as e')
                ->where('e.company_id', $companyId)
                ->where('e.node_id', strtolower($item['sourceRef']['nodeId']))
                ->where('e.revision_kind', $item['sourceRef']['revisionKind'])
                ->where('e.revision_id', strtolower($item['sourceRef']['revisionId']))
                ->whereRaw("e.digest = decode(?, 'hex')", [$item['sourceDigest']]);

            if (isset($item['envelopeRef'])) {
                $query->where('e.id', strtolower($item['envelopeRef']));
            }

            // All constraints (envelopeRef, partyId, actor membership) must hold on the SAME envelope row.
            if (isset($item['partyId'])) {
                $partyId = strtolower($item['partyId']);
                $query->whereExists(static function ($sub) use ($companyId, $partyId, $actorId, $companyWideReader): void {
                    $sub->selectRaw('1')
                        ->from('workflows.signing_parties as p')
                        ->whereColumn('p.company_id', 'e.company_id')
                        ->whereColumn('p.envelope_id', 'e.id')
                        ->where('p.company_id', $companyId)
                        ->where('p.id', $partyId);
                    if (!$companyWideReader) {
                        $sub->where('p.identity_ref', $actorId);
                    }
                });
            } elseif (!$companyWideReader) {
                $query->whereExists(static function ($sub) use ($companyId, $actorId): void {
                    $sub->selectRaw('1')
                        ->from('workflows.signing_parties as p')
                        ->whereColumn('p.company_id', 'e.company_id')
                        ->whereColumn('p.envelope_id', 'e.id')
                        ->where('p.company_id', $companyId)
                        ->where('p.identity_ref', $actorId);
                });
            }

            $results[] = [
                'checkRef' => $item['checkRef'],
                'allowed' => $query->exists(),
            ];
        }

        return $results;
    }
}
