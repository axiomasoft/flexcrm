<?php

declare(strict_types=1);

namespace App\Tenancy;

use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Runtime\Tenancy\TenantRefBridge;
use Tenant\Contracts\Context\ExtensionDecoder;
use Tenant\Contracts\Runtime\PhaseContext;
use Tenant\Data\Context\ExtensionRef;
use Tenant\Data\Context\IsolationContext;
use Tenant\Data\Context\Purpose;
use Tenant\Exceptions\Context\ContextDenied;

final class OrgScopeExtensionDecoder implements ExtensionDecoder
{
    public const string TYPE = 'flexcrm:org_scope';
    public const int VERSION = 1;

    public function validate(ExtensionRef $reference, PhaseContext $context, Purpose $purpose): void
    {
        $admitted = self::requiredScope($context->candidate()->context);
        if ($reference->type !== self::TYPE || $reference->version !== self::VERSION || !$reference->required
            || self::decode($reference) !== $admitted) {
            throw new ContextDenied();
        }
    }

    /** @return array{companyId: string, companyMode: string, activeRoleId: string, activeRoleSlug: string, orgEpoch: string, actorId: string} */
    public static function requiredScope(?IsolationContext $context): array
    {
        foreach ($context?->extensions ?? [] as $reference) {
            if ($reference->type === self::TYPE && $reference->version === self::VERSION && $reference->required) {
                return self::decode($reference);
            }
        }

        throw new ContextDenied();
    }

    /** @return array{companyId: string, companyMode: string, activeRoleId: string, activeRoleSlug: string, orgEpoch: string, actorId: string} */
    private static function decode(ExtensionRef $reference): array
    {
        $refs = $reference->refs;
        if (count($refs) !== 6 || !isset($refs['companyId'], $refs['companyMode'], $refs['activeRoleId'],
                $refs['activeRoleSlug'], $refs['orgEpoch'], $refs['actorId'])
            || !TenantRefBridge::isUuidV7($refs['companyId'])
            || !TenantRefBridge::isUuidV7($refs['actorId'])
            || !TenantRefBridge::isUuidV7($refs['activeRoleId'])
            || !in_array($refs['companyMode'], [ScopeMode::Scoped->value, ScopeMode::HoldingSubtree->value, ScopeMode::HoldingAll->value], true)
            || preg_match('/\A[a-z][a-z0-9_]{0,63}\z/', $refs['activeRoleSlug']) !== 1
            || preg_match('/\A(?:0|[1-9][0-9]{0,18})\z/', $refs['orgEpoch']) !== 1
            || (strlen($refs['orgEpoch']) === 19 && strcmp($refs['orgEpoch'], '9223372036854775807') > 0)) {
            throw new ContextDenied();
        }

        return [
            'companyId' => $refs['companyId'],
            'companyMode' => $refs['companyMode'],
            'activeRoleId' => $refs['activeRoleId'],
            'activeRoleSlug' => $refs['activeRoleSlug'],
            'orgEpoch' => $refs['orgEpoch'],
            'actorId' => $refs['actorId'],
        ];
    }
}
