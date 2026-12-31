<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Application\Services;

use Closure;
use FlexCMS\Kernel\Problem\DomainProblem;
use FlexCMS\Kernel\Problem\ProblemCategory;
use FlexCMS\Sdk\Entity\EntityTypeDescriptor;
use FlexCrm\Sdk\Verticals\VerticalEntityTypeContributor;

/**
 * Automatically wires every `VerticalEntityTypeContributor` entity type into all 10
 * platform contours without touching core module code (`domains/08` §1.4):
 *  1. EntityAuthority (`entities.resolve_access_batch`, `exists_batch`, `get_summary_batch`)
 *  2. Document Drive (`DriveProfile` + Principal-Group URN ACL mirror + statutory hold)
 *  3. Entity Discussions (`DiscussionProfile` + `RedactedEntityBadge` + `suspended_by_seat`)
 *  4. Activity Stream (`ACL-filtered feed projection`)
 *  5. Universal Relations (`EntityRef` graph bindings)
 *  6. Tasks (`task / assignment binding`)
 *  7. Workflows & Approvals (`DAG approval graph binding`)
 *  8. SavedViews (`4-contour FLS anti-oracle`)
 *  9. GlobalSearch (`anti-oracle FTS index strictly on unmasked readable fields`)
 * 10. Audit & 152-FZ Privacy (`RetentionProfile` erasure / statutory hold)
 */
final class VerticalCoreWiringOrchestrator
{
    public const array TEN_CONTOURS = [
        'entity_authority',
        'document_drive',
        'entity_discussions',
        'activity_stream',
        'universal_relations',
        'tasks',
        'workflows_approvals',
        'saved_views',
        'global_search',
        'audit_privacy_152fz',
    ];

    /** @var array<string, list<Closure(EntityTypeDescriptor, string): void>> */
    private array $contourListeners = [];

    /** @var array<string, array{vertical_slug: string, descriptor: EntityTypeDescriptor, contours: array<string, array<string, mixed>>}> */
    private array $wiredEntities = [];

    /**
     * @param Closure(EntityTypeDescriptor, string): void $listener
     */
    public function onContour(string $contourName, Closure $listener): void
    {
        if (! in_array($contourName, self::TEN_CONTOURS, true)) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'vertical_host.unknown_core_contour',
                detail: sprintf('Unknown platform wiring contour "%s".', $contourName),
                context: ['contour' => $contourName],
            );
        }

        $this->contourListeners[$contourName][] = $listener;
    }

    /**
     * Wires all entity types from a `VerticalEntityTypeContributor` across all 10 contours.
     *
     * @return array<string, array<string, array<string, mixed>>> Map of `typeKey => contour => wiringMetadata`
     */
    #[\NoDiscard]
    public function wireContributor(VerticalEntityTypeContributor $contributor): array
    {
        $verticalSlug = $contributor->verticalSlug();
        if (preg_match('/\A[a-z][a-z0-9_]{1,30}\z/', $verticalSlug) !== 1) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'vertical_host.invalid_vertical_slug',
                detail: sprintf('Invalid vertical slug "%s" on VerticalEntityTypeContributor.', $verticalSlug),
            );
        }

        $wiredForContributor = [];

        foreach ($contributor->entityTypes() as $descriptor) {
            $typeKey = $descriptor->typeKey->value;
            $parts = explode('.', $typeKey, 2);

            if (count($parts) !== 2 || $parts[0] !== $verticalSlug || str_starts_with($parts[1], 'vert_')) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'vertical_host.invalid_vertical_entity_type_key',
                    detail: sprintf(
                        'Vertical entity type "%s" must follow "<vertical_slug>.<entity>" without technical schema prefixes.',
                        $typeKey,
                    ),
                    context: ['type_key' => $typeKey, 'vertical_slug' => $verticalSlug],
                );
            }

            $contours = $this->buildTenContourBindings($descriptor, $verticalSlug);
            $this->wiredEntities[$typeKey] = [
                'vertical_slug' => $verticalSlug,
                'descriptor' => $descriptor,
                'contours' => $contours,
            ];
            $wiredForContributor[$typeKey] = $contours;

            foreach (self::TEN_CONTOURS as $contour) {
                foreach ($this->contourListeners[$contour] ?? [] as $listener) {
                    $listener($descriptor, $verticalSlug);
                }
            }
        }

        return $wiredForContributor;
    }

    /**
     * @return array<string, array{vertical_slug: string, descriptor: EntityTypeDescriptor, contours: array<string, array<string, mixed>>}>
     */
    #[\NoDiscard]
    public function wiredRegistry(): array
    {
        return $this->wiredEntities;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function buildTenContourBindings(EntityTypeDescriptor $descriptor, string $verticalSlug): array
    {
        $typeKey = $descriptor->typeKey->value;
        $requiredSlot = $descriptor->requiredAppSlot ?? 'app:'.$verticalSlug;

        $driveProfile = $descriptor->extensions['driveProfile'] ?? null;
        $discussionProfile = $descriptor->extensions['discussionProfile'] ?? null;

        return [
            'entity_authority' => [
                'owner_cell' => $descriptor->ownerApp,
                'qualified_table' => $descriptor->qualifiedTable,
                'batch_limit' => 100,
                'min_caller_budget_ms' => 201,
                'anti_oracle_hidden_equals_not_found' => true,
            ],
            'document_drive' => [
                'enabled' => is_object($driveProfile) && property_exists($driveProfile, 'enabled') ? $driveProfile->enabled : false,
                'profile_code' => is_object($driveProfile) && property_exists($driveProfile, 'profileCode') ? $driveProfile->profileCode : '',
                'default_subfolders' => is_object($driveProfile) && property_exists($driveProfile, 'defaultSubfolders') ? $driveProfile->defaultSubfolders : [],
                'uses_principal_group_urn' => is_object($driveProfile) && property_exists($driveProfile, 'usesPrincipalGroupUrn') ? $driveProfile->usesPrincipalGroupUrn : false,
                'acl_sync_mode' => 'principal_group_urn_mirror',
            ],
            'entity_discussions' => [
                'enabled' => is_object($discussionProfile) && property_exists($discussionProfile, 'enabled') ? $discussionProfile->enabled : false,
                'auto_create_channel' => is_object($discussionProfile) && property_exists($discussionProfile, 'autoCreateChannel') ? $discussionProfile->autoCreateChannel : false,
                'supports_internal_whisper' => is_object($discussionProfile) && property_exists($discussionProfile, 'supportsInternalWhisper') ? $discussionProfile->supportsInternalWhisper : false,
                'read_only_on_merge' => is_object($discussionProfile) && property_exists($discussionProfile, 'readOnlyOnMerge') ? $discussionProfile->readOnlyOnMerge : false,
                'redacted_badge_without_app_seat' => true,
                'seat_revocation_mode' => 'suspended_by_seat',
            ],
            'activity_stream' => [
                'enabled' => true,
                'acl_filtered' => true,
                'required_app_slot' => $requiredSlot,
            ],
            'universal_relations' => [
                'enabled' => true,
                'canonical_urn_prefix' => 'urn:flex:entity:'.$typeKey.':',
            ],
            'tasks' => [
                'attachable' => true,
                'entity_type_key' => $typeKey,
            ],
            'workflows_approvals' => [
                'dag_engine_enabled' => true,
                'supports_boards' => $descriptor->supportsBoards,
            ],
            'saved_views' => [
                'enabled' => $descriptor->supportsSavedViews,
                'four_contour_fls_anti_oracle' => true,
            ],
            'global_search' => [
                'enabled' => true,
                'index_table' => 'access.entity_field_search_index',
                'unmasked_readable_fields_only' => true,
            ],
            'audit_privacy_152fz' => [
                'auditable' => true,
                'default_legal_basis' => $descriptor->retentionProfile->defaultLegalBasis,
                'supports_statutory_legal_hold' => $descriptor->retentionProfile->supportsLegalHold402Fz,
                'min_retention_days' => $descriptor->retentionProfile->minRetentionDays,
            ],
        ];
    }
}
