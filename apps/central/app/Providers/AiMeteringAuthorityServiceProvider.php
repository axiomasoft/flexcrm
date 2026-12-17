<?php

declare(strict_types=1);

namespace FlexCrm\Central\Providers;

use Closure;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexCrm\Modules\AiMetering\Application\Ports\MeteringLedger;
use FlexCrm\Modules\AiMetering\Application\Ports\TarifflerAuthority;
use FlexCrm\Modules\AiMetering\Domain\MeteringScope;
use FlexCrm\Modules\AiMetering\Domain\Problems\AiMeteringProblems;
use FlexCrm\Modules\Entitlements\Application\AuthorityContext;
use FlexCrm\Modules\Entitlements\Application\AuthorityGrant;
use FlexCrm\Modules\Entitlements\Infrastructure\Database\CentralDatabase;
use FlexCrm\Modules\Entitlements\Infrastructure\Snapshot\SnapshotAuthorityGrants;
use Illuminate\Support\ServiceProvider;
use Tariffler\Core\Access\DecideAccess;
use Tariffler\Core\Data\CommandIdentity;
use Tariffler\Core\Data\Ref;
use Tariffler\Quotas\Usage\CorrectUsage;
use Tariffler\Quotas\Usage\DispatchReservation;
use Tariffler\Quotas\Usage\ReadUsage;
use Tariffler\Quotas\Usage\ReserveUsage;
use Tariffler\Quotas\Usage\SettleUsage;

// Central composes the metering port with the existing account entitlement authority.
final class AiMeteringAuthorityServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(TarifflerAuthority::class, static fn ($app) => new class(
            $app->make(MeteringLedger::class), $app->make(CentralDatabase::class),
            $app->make(SnapshotAuthorityGrants::class), $app->make(AuthorityContext::class),
        ) implements TarifflerAuthority {
            public function __construct(
                private readonly MeteringLedger $ledger,
                private readonly CentralDatabase $database,
                private readonly SnapshotAuthorityGrants $grants,
                private readonly AuthorityContext $context,
            ) {}

            public function runRead(MeteringScope $scope, string $action, Closure $operation): mixed
            {
                if (!in_array($action, [DecideAccess::ACTION, ReadUsage::REMAINING], true)) {
                    throw AiMeteringProblems::unavailable();
                }
                $grant = $this->grant($scope, $action);

                return $this->context->withVerifiedGrant(new AuthorityGrant(
                    $grant->spaceId, $scope->account, $grant->actorType, $grant->actorId, $action,
                    null, null, $grant->authorityEpoch, $grant->sourceSequence, $grant->checkedAt,
                    $grant->expiresAt, hash('sha256', $grant->digest."\n".$action),
                ), $operation);
            }

            public function runCommand(MeteringScope $scope, CommandIdentity $identity, Closure $operation): mixed
            {
                if (!in_array($identity->kind, [
                    ReserveUsage::ACTION, DispatchReservation::AUTHORIZE, DispatchReservation::RENEW,
                    DispatchReservation::RELEASE, DispatchReservation::NO_EFFECT, SettleUsage::SETTLE, CorrectUsage::ACTION,
                ], true) || $identity->digestVersion !== 1 || preg_match('/\A[a-f0-9]{64}\z/', $identity->inputDigest) !== 1
                    || preg_match('/\A[a-f0-9]{64}\z/', $identity->operationKey) !== 1) {
                    throw AiMeteringProblems::unavailable();
                }

                $grant = $this->grant($scope, $identity->operationKey);
                if ($identity->space->key() !== (new Ref('tariffler', 'space', $grant->spaceId))->key()
                    || $identity->source->key() !== (new Ref('flexcrm', 'ai', $scope->account.':'.$scope->company))->key()) {
                    throw AiMeteringProblems::invalidTenantBinding();
                }

                return $this->context->withVerifiedGrant(new AuthorityGrant(
                    $grant->spaceId, $scope->account, $grant->actorType, $grant->actorId, $identity->kind,
                    null, $identity->operationKey, $grant->authorityEpoch, $grant->sourceSequence, $grant->checkedAt,
                    $grant->expiresAt, $identity->inputDigest,
                ), static fn () => $operation($identity));
            }

            private function grant(MeteringScope $scope, string $operation): AuthorityGrant
            {
                if (!UuidV7::isValid($scope->account) || !UuidV7::isValid($scope->company)
                    || preg_match('/\A[A-Za-z0-9:._-]{1,128}\z/', $scope->incarnation) !== 1) {
                    throw AiMeteringProblems::invalidTenantBinding();
                }
                $this->ledger->assertOutsideTransaction();
                $this->ledger->assertBinding($scope);

                return $this->grants->forAccount($this->database->verifiedControlPlane(), $scope->account, $operation);
            }
        });
    }
}
