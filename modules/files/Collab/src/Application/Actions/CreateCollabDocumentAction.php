<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Collab\Application\Actions;

use Closure;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexCrm\Modules\Collab\Domain\Problems\CollabProblems;
use FlexCrm\Modules\Collab\Domain\Revocation\PermissionScope;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

/**
 * Creates a collaborative Hocuspocus document node with create-only `files.collab_rooms` seeding
 * (`INSERT ... ON CONFLICT DO NOTHING`, Wire #14*).
 */
#[Operation(
    id: 'files.nodes.create_collab_document',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::NONE,
    summary: 'Create a collaborative Hocuspocus document node with create-only collab_rooms seeding.',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/collab/documents', successStatus: 201)]
#[ExposeWire(
    path: '/internal/v1/files/nodes/create-collab-document',
    allowedCallers: ['crm', 'files', 'ai'],
    mutation: true,
)]
#[RequiresPermission('collab.document.create')]
#[RequiresEntitlement(featureKey: 'collab.core.enabled', appSlot: 'addon:collab')]
final readonly class CreateCollabDocumentAction
{
    public const string ROOM_NAME_PATTERN = '/\A[A-Za-z0-9_-]{24,256}\z/';
    private const string DRIVE_NS = '01950000-0000-7000-8000-000000c011ab';

    /**
     * @param Closure(array<string, mixed>): array{node_id: string, room_name: string, room_generation: int, created: bool} $roomSeeder
     */
    public function __construct(
        private Closure $roomSeeder,
        private JcsCanonicalizer $jcs = new JcsCanonicalizer(),
    ) {}

    #[\NoDiscard]
    public function execute(CreateCollabDocumentInput $input, OperationContext $ctx): CreateCollabDocumentOutput
    {
        $companyId = $ctx->activeCompanyId?->value ?? throw CollabProblems::fromCode('scope_required', 403, detail: 'A verified company scope is required.');

        if (! PermissionScope::isUuid($input->driveId)
            || ($input->parentId !== null && ! PermissionScope::isUuid($input->parentId))) {
            throw CollabProblems::fromCode('validation_failed', 422, detail: 'Valid drive_id and optional parent_id UUIDs are required.');
        }

        $name = trim($input->name);
        if ($name === '' || mb_strlen($name) > 255 || str_contains($name, '/') || str_contains($name, '\\')) {
            throw CollabProblems::fromCode('validation_failed', 422, detail: 'Document name must be 1..255 characters without path separators.');
        }

        $jcsDigest = hash('sha256', $this->jcs->canonicalizeValue([
            'account_id' => $ctx->accountId->value,
            'company_id' => $companyId,
            'drive_id' => strtolower($input->driveId),
            'parent_id' => $input->parentId !== null ? strtolower($input->parentId) : null,
            'name' => $name,
            'idempotency_key' => $ctx->idempotencyKey,
        ]));

        $nodeId = $input->nodeId ?? self::deterministicUuidV5(self::DRIVE_NS, $jcsDigest);
        if (! PermissionScope::isUuid($nodeId)) {
            throw CollabProblems::fromCode('validation_failed', 422, detail: 'node_id must be a valid UUID.');
        }

        $roomName = $input->roomName ?? ('collab-doc-'.str_replace('-', '', $nodeId));
        if (preg_match(self::ROOM_NAME_PATTERN, $roomName) !== 1) {
            throw CollabProblems::fromCode('invalid_room_name', 422, detail: 'Collab room_name must match /^[A-Za-z0-9_-]{24,256}$/.');
        }

        $seeded = ($this->roomSeeder)([
            'account_id' => $ctx->accountId->value,
            'company_id' => $companyId,
            'drive_id' => strtolower($input->driveId),
            'parent_id' => $input->parentId !== null ? strtolower($input->parentId) : null,
            'node_id' => strtolower($nodeId),
            'name' => $name,
            'room_name' => $roomName,
            'created_by_user_id' => $ctx->actorUserId->value,
            'jcs_digest' => $jcsDigest,
        ]);

        return new CreateCollabDocumentOutput(
            nodeId: $seeded['node_id'],
            driveId: strtolower($input->driveId),
            roomName: $seeded['room_name'],
            roomGeneration: $seeded['room_generation'],
            jcsDigest: $jcsDigest,
            outboxEvent: 'files.node.created.v1',
        );
    }

    private static function deterministicUuidV5(string $namespace, string $name): string
    {
        $hash = sha1(str_replace('-', '', $namespace).$name);

        return sprintf(
            '%s-%s-5%s-%x%s-%s',
            substr($hash, 0, 8),
            substr($hash, 8, 4),
            substr($hash, 13, 3),
            (hexdec(substr($hash, 16, 2)) & 0x3F) | 0x80,
            substr($hash, 18, 2),
            substr($hash, 20, 12),
        );
    }
}

final readonly class CreateCollabDocumentInput
{
    public function __construct(
        public string $driveId,
        public string $name,
        public ?string $parentId = null,
        public ?string $nodeId = null,
        public ?string $roomName = null,
    ) {}
}

final readonly class CreateCollabDocumentOutput
{
    public function __construct(
        public string $nodeId,
        public string $driveId,
        public string $roomName,
        public int $roomGeneration,
        public string $jcsDigest,
        public string $outboxEvent,
    ) {}
}
