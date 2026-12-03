<?php

declare(strict_types=1);

namespace FlexCrm\Modules\EntityDirectory\Application\Actions;

use FlexChassis\Kernel\Json\DuplicateJsonKeyException;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Json\StreamingJsonLexer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\EntityDirectory\Application\Dto\EntityRelationDto;
use FlexCrm\Modules\EntityDirectory\Application\Services\EntityAuthorityService;
use FlexCrm\Modules\EntityDirectory\Domain\Contracts\EntityRelationRepository;
use FlexCrm\Modules\EntityDirectory\Domain\Contracts\IdempotencyKeyStore;
use FlexCrm\Modules\EntityDirectory\Domain\Entities\EntityRelation;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Entity\EntityAccessRequestItem;
use FlexCrm\Sdk\Entity\EntityRef;
use FlexCrm\Sdk\Operations\OperationContext;
use InvalidArgumentException;
use JsonException;

/**
 * Links two entities in `entities.entity_relations` and emits `core.entity.updated.v1` for both ends
 * (transactional outbox). Both ends are checked through the EntityAuthority (`relation_link` purpose): a hidden end
 * is reported exactly like a missing one (anti-oracle). Replays are served from `entities.idempotency_keys`.
 */
#[Operation(
    id: 'entities.relations.link',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::OPTIONAL_ELICITATION,
    transactional: true,
    defaultTimeoutMs: 5000,
    summary: 'Link two entities in the relation graph (dual-end ACL, JCS idempotency, core.entity.updated.v1).',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/entities/relations', successStatus: 201)]
#[ExposeWire(path: '/internal/v1/entities/relations/link', allowedCallers: ['crm', 'ai'], mutation: true)]
#[ExposeMcp(
    name: 'entities_link_related',
    description: 'Link two CRM entities with a typed relation; both entities must be visible to the active role.',
    idempotentHint: true,
)]
#[RequiresPermission('entities.relation.link')]
#[RequiresEntitlement(featureKey: 'ai.mcp.enabled', appSlot: 'plan:base')]
final readonly class LinkEntitiesAction
{
    /** Allowed actions (any of) on the source end that authorize creating an outgoing edge. */
    public const array LINK_ACTIONS = ['link', 'edit'];

    private const int MAX_METADATA_KEYS = 16;

    private const int MAX_METADATA_BYTES = 4096;

    public function __construct(
        private EntityRelationRepository $relations,
        private EntityAuthorityService $authority,
        private IdempotencyKeyStore $idempotency,
        private JcsCanonicalizer $jcs = new JcsCanonicalizer(),
    ) {}

    #[\NoDiscard]
    public function execute(LinkEntitiesInput $input, OperationContext $ctx): LinkEntitiesOutput
    {
        $company = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'entities.active_company_required',
            detail: 'Linking entities requires an active company.',
        );
        try {
            $source = EntityRef::of($input->sourceType, $input->sourceId);
            $target = EntityRef::of($input->targetType, $input->targetId);
        } catch (InvalidArgumentException $error) {
            throw self::invalid($error->getMessage());
        }
        if (preg_match(EntityRelation::KIND_PATTERN, $input->relationKind) !== 1) {
            throw self::invalid('relation_kind must be lowercase snake_case (2..64 chars).');
        }
        $canonical = $this->canonicalMetadata($this->decodeMetadataJson($input->metadataJson));

        $claimKey = $ctx->idempotencyKey;
        if ($claimKey !== null) {
            $hash = hash('sha256', $this->jcs->canonicalizeValue($input->canonicalRequest($canonical), true));
            $claim = $this->idempotency->claim($ctx->accountId->value, $claimKey, $hash);
            if (! $claim['is_new']) {
                if ($claim['response_payload'] === null) {
                    throw new DomainProblem(
                        category: ProblemCategory::Conflict,
                        errorCode: 'entities.command_in_progress',
                        detail: 'A request with this idempotency key is still in progress.',
                        retryable: true,
                        retryAfterSeconds: 1,
                    );
                }

                return LinkEntitiesOutput::fromReplay($claim['response_payload']);
            }
        }

        [$sourceDecision, $targetDecision] = $this->authority->resolveAccess([
            new EntityAccessRequestItem($source->type, $source->id),
            new EntityAccessRequestItem($target->type, $target->id),
        ], $ctx);
        if (! $sourceDecision->visible || ! $targetDecision->visible) {
            throw new DomainProblem(
                category: ProblemCategory::NotFound,
                errorCode: 'entities.relation_endpoint_unavailable',
                detail: 'One of the entities does not exist or is not accessible.',
            );
        }
        $mayLink = false;
        foreach (self::LINK_ACTIONS as $action) {
            $mayLink = $mayLink || $sourceDecision->allows($action);
        }
        if (! $mayLink) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'entities.relation_link_forbidden',
                detail: 'The active role may not link this entity.',
            );
        }

        $result = $this->relations->link([
            'company_id' => $company,
            'source_type' => $source->type->value,
            'source_id' => $source->id->value,
            'target_type' => $target->type->value,
            'target_id' => $target->id->value,
            'relation_kind' => $input->relationKind,
            'metadata' => $canonical,
            'created_by_actor_id' => $ctx->actorUserId->value,
        ], self::eventContext($ctx, $company));

        $output = new LinkEntitiesOutput(EntityRelationDto::fromArray(EntityRelation::fromRecord($result['relation'])->toArray()), $result['changed']);
        if ($claimKey !== null) {
            $this->idempotency->complete($ctx->accountId->value, $claimKey, 201, $output->toArray());
        }

        return $output;
    }

    /**
     * @return array<array-key, mixed>
     */
    private function decodeMetadataJson(string $rawJson): array
    {
        $trimmed = trim($rawJson);
        if ($trimmed === '' || $trimmed === '{}') {
            return [];
        }

        try {
            if (function_exists('mb_convert_encoding')) {
                StreamingJsonLexer::scan($rawJson);
            }
            $decoded = json_decode($rawJson, true, 16, JSON_THROW_ON_ERROR);
        } catch (DuplicateJsonKeyException|JsonException $error) {
            throw self::invalid('metadata_json must be a valid JSON object without duplicate keys: '.$error->getMessage());
        }

        if (! is_array($decoded) || ($decoded !== [] && array_is_list($decoded))) {
            throw self::invalid('metadata_json must decode to a JSON object.');
        }

        return $decoded;
    }

    /**
     * @param array<array-key, mixed> $metadata
     * @return array<string, string|int|bool|null>
     */
    private function canonicalMetadata(array $metadata): array
    {
        if (count($metadata) > self::MAX_METADATA_KEYS || ($metadata !== [] && array_is_list($metadata))) {
            throw self::invalid(sprintf('metadata must be an object with at most %d keys.', self::MAX_METADATA_KEYS));
        }
        $clean = [];
        foreach ($metadata as $key => $value) {
            if (! is_string($key) || preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $key) !== 1) {
                throw self::invalid('metadata keys must be lowercase snake_case.');
            }
            if (! (is_string($value) || is_int($value) || is_bool($value) || $value === null)) {
                throw self::invalid('metadata values must be strings, integers, booleans or null.');
            }
            $clean[$key] = $value;
        }
        ksort($clean, SORT_STRING);
        if ($clean !== [] && strlen($this->jcs->canonicalizeValue($clean, true)) > self::MAX_METADATA_BYTES) {
            throw self::invalid(sprintf('metadata must not exceed %d bytes.', self::MAX_METADATA_BYTES));
        }

        return $clean;
    }

    /**
     * @return array{account_id: string, company_id: string, actor_id: string, active_role_id: ?string, traceparent: string, operation_id: string}
     */
    private static function eventContext(OperationContext $ctx, string $company): array
    {
        return [
            'account_id' => $ctx->accountId->value,
            'company_id' => $company,
            'actor_id' => $ctx->actorUserId->value,
            'active_role_id' => $ctx->activeRoleId?->value,
            'traceparent' => $ctx->traceparent,
            'operation_id' => $ctx->operationId->value,
        ];
    }

    private static function invalid(string $detail): DomainProblem
    {
        return new DomainProblem(
            category: ProblemCategory::Validation,
            errorCode: 'entities.validation_failed',
            detail: $detail,
        );
    }
}
