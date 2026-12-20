<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates\Application\Queries;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\DocumentTemplates\Application\Dtos\DocumentTemplatesPayloadOutput;
use FlexCrm\Modules\DocumentTemplates\Application\Support\OperationScopeResolver;
use FlexCrm\Modules\DocumentTemplates\Domain\Problems\DocumentTemplatesProblems;
use FlexCrm\Modules\DocumentTemplates\Infrastructure\Repositories\SealRenderedRevisionRepository;
use FlexCrm\Modules\DocumentTemplates\Infrastructure\Wire\WorkflowsSigningSafeAccessClient;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\FromQuery;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

#[Operation(
    id: 'files.signing.safe.list',
    mutation: false,
    transactional: false,
    summary: 'List signing safe artifacts authorized by both Files ACL and Workflows envelope access',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/files/signing/safe', successStatus: 200)]
#[RequiresPermission('files.signing.safe.view')]
#[RequiresEntitlement(featureKey: 'files.templates.enabled')]
final readonly class ListSigningSafeQuery
{
    public function __construct(
        private SealRenderedRevisionRepository $seals,
        private WorkflowsSigningSafeAccessClient $safeAccess,
        private ?ScopeContext $boundScope = null,
    ) {}

    #[\NoDiscard]
    public function execute(#[FromQuery] SigningSafeInput $in, OperationContext $ctx): DocumentTemplatesPayloadOutput
    {
        $scope = OperationScopeResolver::resolve($this->boundScope, $ctx);
        [$afterIssuedAt, $afterId] = self::decodeCursor($in->cursor, $scope);

        $candidates = $this->seals->listSafeCandidates(
            scope: $scope,
            state: $in->state,
            from: $in->from,
            until: $in->until,
            afterIssuedAt: $afterIssuedAt,
            afterId: $afterId,
            limit: min(50, $in->limit),
        );
        if ($candidates === []) {
            return new DocumentTemplatesPayloadOutput(['items' => [], 'nextCursor' => null]);
        }

        $checks = [];
        foreach ($candidates as $candidate) {
            $check = [
                'checkRef' => $candidate['artifactId'],
                'sourceRef' => [
                    'nodeId' => $candidate['nodeId'],
                    'revisionKind' => $candidate['revisionKind'],
                    'revisionId' => $candidate['revisionRef'],
                ],
                'sourceDigest' => $candidate['sourceDigest'],
            ];
            if ($in->partyId !== null) {
                $check['partyId'] = $in->partyId;
            }
            $checks[] = $check;
        }

        // Cross-cell authorization executes strictly outside any Files DB transaction.
        $decisions = $this->safeAccess->checkBatch($scope, 'read', $checks);
        $items = [];
        foreach ($candidates as $candidate) {
            if (($decisions[$candidate['artifactId']] ?? false) !== true) {
                continue;
            }
            $items[] = [
                'artifactId' => $candidate['artifactId'],
                'nodeId' => $candidate['nodeId'],
                'revisionKind' => $candidate['revisionKind'],
                'revisionRef' => $candidate['revisionRef'],
                'state' => $candidate['state'],
                'hold' => $candidate['hold'],
                'issuedAt' => $candidate['issuedAt'],
            ];
        }

        $nextCursor = null;
        if (count($candidates) === min(50, $in->limit)) {
            $last = $candidates[count($candidates) - 1];
            $nextCursor = self::encodeCursor($last['issuedAt'], $last['artifactId'], $scope);
        }

        return new DocumentTemplatesPayloadOutput(['items' => $items, 'nextCursor' => $nextCursor]);
    }

    private static function encodeCursor(string $issuedAt, string $id, ScopeContext $scope): string
    {
        $payload = json_encode([
            't' => $scope->accountId,
            'c' => $scope->scopeId,
            'a' => $scope->actorId,
            'r' => $scope->activeRoleId,
            'i' => $issuedAt,
            'd' => $id,
        ], JSON_THROW_ON_ERROR);

        return rtrim(strtr(base64_encode($payload), '+/', '-_'), '=');
    }

    /** @return array{?string, ?string} */
    private static function decodeCursor(?string $cursor, ScopeContext $scope): array
    {
        if ($cursor === null || $cursor === '') {
            return [null, null];
        }
        if (strlen($cursor) > 512 || preg_match('/\A[A-Za-z0-9_-]+\z/', $cursor) !== 1) {
            throw DocumentTemplatesProblems::fromCode('invalid_cursor', 422);
        }
        $raw = base64_decode(strtr($cursor, '-_', '+/'), true);
        $decoded = $raw === false ? null : json_decode($raw, true);
        if (!is_array($decoded)
            || ($decoded['t'] ?? null) !== $scope->accountId
            || ($decoded['c'] ?? null) !== $scope->scopeId
            || ($decoded['a'] ?? null) !== $scope->actorId
            || ($decoded['r'] ?? null) !== $scope->activeRoleId
            || !is_string($decoded['i'] ?? null)
            || !is_string($decoded['d'] ?? null)
            || preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i', $decoded['d']) !== 1) {
            throw DocumentTemplatesProblems::fromCode('invalid_cursor', 422);
        }

        return [$decoded['i'], $decoded['d']];
    }
}

final readonly class SigningSafeInput
{
    public function __construct(
        public ?string $partyId = null,
        public ?string $state = null,
        public ?string $from = null,
        public ?string $until = null,
        public ?string $cursor = null,
        public int $limit = 25,
    ) {
        if (($partyId !== null && preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i', $partyId) !== 1)
            || ($state !== null && !in_array($state, ['sealed', 'held'], true))
            || $limit < 1 || $limit > 50) {
            throw DocumentTemplatesProblems::fromCode('invalid_safe_filter', 422);
        }
    }
}
