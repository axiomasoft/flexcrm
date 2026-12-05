<?php

declare(strict_types=1);

use FlexCrm\Feed\FeedFeaturesServiceProvider;
use FlexCrm\Feed\FeedTenantBoundaryServiceProvider;
use FlexCrm\Modules\Audit\Domain\AuditAccess;
use FlexCrm\Modules\Audit\Infrastructure\EventsAuditServiceProvider;
use FlexCrm\Modules\Audit\Infrastructure\Security\PgAuditRoleProofResolver;
use FlexCrm\Modules\Audit\Presentation\Http\AuditPrincipal;
use FlexCrm\Modules\Feed\CompanyFeedServiceProvider;
use FlexCrm\Modules\Feed\Domain\FeedAccess;
use FlexCrm\Modules\Feed\Infrastructure\SocKit\SocKitBindings;
use FlexCrm\Modules\Feed\Presentation\Http\FeedPrincipal;
use Illuminate\Http\Request;

app()->bindIf(FeedPrincipal::class, static fn (): FeedPrincipal => new FeedPrincipal(
    static function (Request $request): ?FeedAccess {
        $admitted = $request->attributes->get(FeedAccess::class);

        return $admitted instanceof FeedAccess ? $admitted : null;
    },
));

app()->bindIf(AuditPrincipal::class, static fn ($app): AuditPrincipal => new AuditPrincipal(
    static function (Request $request) use ($app): ?AuditAccess {
        $feedAccess = $request->attributes->get(FeedAccess::class);
        if ($feedAccess instanceof FeedAccess) {
            return new AuditAccess($feedAccess->scope, $feedAccess->capabilities, $feedAccess->wireClaims);
        }
        $token = $request->bearerToken();
        if (!is_string($token) || $token === '' || !$app->bound(PgAuditRoleProofResolver::class)) {
            return null;
        }
        try {
            $role = $app->make(PgAuditRoleProofResolver::class)->resolve($token, requiredPermission: null);

            return new AuditAccess($role->scope, $role->permissions());
        } catch (\InvalidArgumentException) {
            return null;
        }
    },
));

return [
    FeedTenantBoundaryServiceProvider::class,
    CompanyFeedServiceProvider::class,
    SocKitBindings::class,
    EventsAuditServiceProvider::class,
    FeedFeaturesServiceProvider::class,
];
