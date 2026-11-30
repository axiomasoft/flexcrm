<?php

declare(strict_types=1);

namespace FlexCrm\Modules\GlobalIdentity\Infrastructure;

use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexChassis\Wire\Server\WireCommandStore;
use FlexChassis\Wire\Signing\WireHeaderConfig;
use FlexChassis\Wire\WireProtocol;
use FlexCrm\Modules\GlobalIdentity\Application\Ed25519AssertionIssuer;
use FlexCrm\Modules\GlobalIdentity\Application\Ports\ClockPort;
use FlexCrm\Modules\GlobalIdentity\Application\Ports\IdentityEventPublisherPort;
use FlexCrm\Modules\GlobalIdentity\Application\Ports\IdentityRepositoryPort;
use FlexCrm\Modules\GlobalIdentity\Application\Ports\IdGeneratorPort;
use FlexCrm\Modules\GlobalIdentity\Application\Ports\ImpersonationRepositoryPort;
use FlexCrm\Modules\GlobalIdentity\Application\Ports\InvitationRepositoryPort;
use FlexCrm\Modules\GlobalIdentity\Application\Ports\MembershipRepositoryPort;
use FlexCrm\Modules\GlobalIdentity\Application\Ports\PasswordHasherPort;
use FlexCrm\Modules\GlobalIdentity\Application\Ports\PasswordResetDeliveryPort;
use FlexCrm\Modules\GlobalIdentity\Application\Ports\PasswordResetRepositoryPort;
use FlexCrm\Modules\GlobalIdentity\Application\Ports\PersonalAccessTokenRepositoryPort;
use FlexCrm\Modules\GlobalIdentity\Application\Ports\RevocationNotifierPort;
use FlexCrm\Modules\GlobalIdentity\Application\Ports\RevocationRepositoryPort;
use FlexCrm\Modules\GlobalIdentity\Application\Ports\SessionRepositoryPort;
use FlexCrm\Modules\GlobalIdentity\Application\Ports\TransactionManagerPort;
use FlexCrm\Modules\GlobalIdentity\Application\Ports\TwoFactorProviderPort;
use FlexCrm\Modules\GlobalIdentity\Application\Ports\TwoFactorRepositoryPort;
use FlexCrm\Modules\GlobalIdentity\Contracts\RevocationProof;
use FlexCrm\Modules\GlobalIdentity\Contracts\SignedIdentityTokens;
use FlexCrm\Modules\GlobalIdentity\Contracts\SigningKeys;
use FlexCrm\Modules\GlobalIdentity\Infrastructure\Adapters\Argon2PasswordHasher;
use FlexCrm\Modules\GlobalIdentity\Infrastructure\Adapters\FortifyTwoFactorProvider;
use FlexCrm\Modules\GlobalIdentity\Infrastructure\Adapters\LaravelPasswordResetDelivery;
use FlexCrm\Modules\GlobalIdentity\Infrastructure\Adapters\OutboxIdentityEventPublisher;
use FlexCrm\Modules\GlobalIdentity\Infrastructure\Adapters\PostgresTransactionManager;
use FlexCrm\Modules\GlobalIdentity\Infrastructure\Adapters\RedisRevocationNotifier;
use FlexCrm\Modules\GlobalIdentity\Infrastructure\Adapters\SystemClock;
use FlexCrm\Modules\GlobalIdentity\Infrastructure\Adapters\UuidV7Generator;
use FlexCrm\Modules\GlobalIdentity\Infrastructure\Repositories\PostgresIdentityRepository;
use FlexCrm\Modules\GlobalIdentity\Infrastructure\Repositories\PostgresImpersonationRepository;
use FlexCrm\Modules\GlobalIdentity\Infrastructure\Repositories\PostgresInvitationRepository;
use FlexCrm\Modules\GlobalIdentity\Infrastructure\Repositories\PostgresMembershipRepository;
use FlexCrm\Modules\GlobalIdentity\Infrastructure\Repositories\PostgresPasswordResetRepository;
use FlexCrm\Modules\GlobalIdentity\Infrastructure\Repositories\PostgresPersonalAccessTokenRepository;
use FlexCrm\Modules\GlobalIdentity\Infrastructure\Repositories\PostgresRevocationRepository;
use FlexCrm\Modules\GlobalIdentity\Infrastructure\Repositories\PostgresSessionRepository;
use FlexCrm\Modules\GlobalIdentity\Infrastructure\Repositories\PostgresTwoFactorRepository;
use Illuminate\Foundation\Application;

final class IdentityPortBindings
{
    public static function register(Application $app): void
    {
        $app->singleton(IdentityDatabase::class);
        $app->singleton(RevocationProof::class, RedisRevocation::class);
        $app->singleton(SigningKeys::class, static fn () => new MountedSigningKeys(
            new FileSecrets((string) config('auth_idp.key_directory')),
        ));
        $app->singleton(SignedIdentityTokens::class, static fn (Application $c) => new Ed25519TokenCodec(
            $c->make(SigningKeys::class), $c->make(JcsCanonicalizer::class), (string) config('auth_idp.issuer'),
        ));
        $app->singleton(Ed25519AssertionIssuer::class);
        $app->singleton(WireCommandStore::class, static fn () => new WireCommandStore('identity', 'cp_identities_wire_commands', true));
        $app->singleton(WireProtocol::class, static fn () => new WireProtocol(
            new WireHeaderConfig('FlexCrm', 'central', [
                'central', 'crm', 'files', 'comms', 'ai', (string) config('auth_idp.wire_edge_issuer'),
            ], signatureSuffix: 'Context-Sig'),
            new MountedWireKeys(new FileSecrets((string) config('auth_idp.wire_key_directory'))),
        ));

        $app->singleton(ClockPort::class, SystemClock::class);
        $app->singleton(IdGeneratorPort::class, UuidV7Generator::class);
        $app->singleton(PasswordHasherPort::class, Argon2PasswordHasher::class);
        $app->singleton(TransactionManagerPort::class, PostgresTransactionManager::class);
        $app->singleton(IdentityEventPublisherPort::class, OutboxIdentityEventPublisher::class);
        $app->singleton(RevocationNotifierPort::class, RedisRevocationNotifier::class);
        $app->singleton(PasswordResetDeliveryPort::class, LaravelPasswordResetDelivery::class);
        $app->singleton(TwoFactorProviderPort::class, FortifyTwoFactorProvider::class);

        $app->singleton(IdentityRepositoryPort::class, PostgresIdentityRepository::class);
        $app->singleton(MembershipRepositoryPort::class, PostgresMembershipRepository::class);
        $app->singleton(RevocationRepositoryPort::class, PostgresRevocationRepository::class);
        $app->singleton(SessionRepositoryPort::class, PostgresSessionRepository::class);
        $app->singleton(ImpersonationRepositoryPort::class, PostgresImpersonationRepository::class);
        $app->singleton(InvitationRepositoryPort::class, PostgresInvitationRepository::class);
        $app->singleton(PersonalAccessTokenRepositoryPort::class, PostgresPersonalAccessTokenRepository::class);
        $app->singleton(PasswordResetRepositoryPort::class, PostgresPasswordResetRepository::class);
        $app->singleton(TwoFactorRepositoryPort::class, PostgresTwoFactorRepository::class);
    }
}
