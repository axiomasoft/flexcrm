<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Application\Queries;

use FlexCrm\Sdk\Entitlements\TaskEntitlements;
use DateTimeImmutable;
use Exception;
use FlexCrm\Modules\Access\Contracts\AccessPipeline;
use FlexCrm\Modules\Access\Contracts\PreparedAuthorization;
use FlexCrm\Modules\Workflows\Application\Dtos\WorkflowPayloadOutput;
use FlexCrm\Modules\Workflows\Domain\Problems\WorkflowsProblems;
use FlexCrm\Modules\Workflows\Infrastructure\Repositories\CreateSigningEnvelopeRepository;
use Flex\Sdk\Attributes\ExposeRest;
use Flex\Sdk\Attributes\FromQuery;
use Flex\Sdk\Attributes\HttpMethod;
use Flex\Sdk\Attributes\Operation;
use Flex\Sdk\Attributes\RequiresEntitlement;
use Flex\Sdk\Attributes\RequiresPermission;
use Flex\Sdk\Operations\OperationContext;
use Illuminate\Database\ConnectionInterface;

#[Operation(
    id: 'workflows.signing.profiles.list',
    mutation: false,
    summary: 'List signing provider profiles without exposing configRef',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/processes/signing/profiles', successStatus: 200)]
#[RequiresPermission('workflows.signing.profile.view')]
#[RequiresEntitlement(featureKey: TaskEntitlements::DYNAMIC_WORKFLOWS)]
final readonly class ListSigningProfilesQuery
{
    public function __construct(
        private AccessPipeline $access,
        private CreateSigningEnvelopeRepository $repository,
    ) {}

    #[\NoDiscard]
    public function execute(#[FromQuery] ListSigningProfilesInput $in, OperationContext $ctx): WorkflowPayloadOutput
    {
        $grant = $this->access->prepare(
            permission: 'workflows.signing.profile.view',
            fields: ['profileRef', 'legalEntityRef', 'provider', 'providerScopeKey', 'profileVersion', 'validFrom', 'retiredAt'],
            feature: TaskEntitlements::DYNAMIC_WORKFLOWS,
            collection: true,
        );
        [$afterValidFrom, $afterId] = self::decodeCursor($in->cursor, $grant);

        /** @var array<string, mixed> $page */
        $page = $this->access->execute(
            $grant,
            fn (ConnectionInterface $db): array => $this->repository->listProfiles(
                db: $db,
                accountId: $grant->accountId,
                companyId: $grant->companyId,
                actorId: $grant->actorId,
                activeRoleId: $grant->activeRoleId,
                legalEntityRef: $in->legalEntityRef,
                provider: $in->provider,
                state: $in->state,
                afterValidFrom: $afterValidFrom,
                afterId: $afterId,
                limit: $in->limit,
            ),
        );

        return new WorkflowPayloadOutput($page);
    }

    /** @return array{?string, ?string} */
    private static function decodeCursor(?string $cursor, PreparedAuthorization $grant): array
    {
        if ($cursor === null || $cursor === '') {
            return [null, null];
        }
        if (strlen($cursor) > 512 || preg_match('/\A[A-Za-z0-9_-]+\z/', $cursor) !== 1) {
            throw WorkflowsProblems::fromCode('validation_failed', 422, 'Invalid profile cursor.');
        }
        $raw = base64_decode(strtr($cursor, '-_', '+/'), true);
        $data = $raw === false ? null : json_decode($raw, true);
        if (!is_array($data)
            || ($data['t'] ?? null) !== $grant->accountId
            || ($data['c'] ?? null) !== $grant->companyId
            || ($data['a'] ?? null) !== $grant->actorId
            || ($data['r'] ?? null) !== $grant->activeRoleId
            || !is_string($data['v'] ?? null)
            || !self::isValidTimestamp($data['v'])
            || !is_string($data['i'] ?? null)
            || preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i', $data['i']) !== 1) {
            throw WorkflowsProblems::fromCode('validation_failed', 422, 'Invalid profile cursor.');
        }

        return [$data['v'], strtolower($data['i'])];
    }

    private static function isValidTimestamp(string $value): bool
    {
        if (preg_match('/\A\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}(?::?\d{2})?)\z/', $value) !== 1) {
            return false;
        }
        try {
            new DateTimeImmutable($value);
            $errors = DateTimeImmutable::getLastErrors();

            return $errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0);
        } catch (Exception) {
            return false;
        }
    }
}
