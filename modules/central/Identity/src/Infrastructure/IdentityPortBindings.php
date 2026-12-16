<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Identity\Infrastructure;

use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexChassis\Wire\Server\WireCommandStore;
use FlexCrm\Modules\Identity\Application\Ed25519AssertionIssuer;
use FlexCrm\Modules\Identity\Application\Ports\Clock;
use FlexCrm\Modules\Identity\Application\Ports\IdentityEventPublisher;
use FlexCrm\Modules\Identity\Application\Ports\IdentityRepository;
use FlexCrm\Modules\Identity\Application\Ports\IdGenerator;
use FlexCrm\Modules\Identity\Application\Ports\ImpersonationRepository;
use FlexCrm\Modules\Identity\Application\Ports\InvitationRepository;
use FlexCrm\Modules\Identity\Application\Ports\MembershipRepository;
use FlexCrm\Modules\Identity\Application\Ports\PasswordHasher;
use FlexCrm\Modules\Identity\Application\Ports\PasswordResetDelivery;
use FlexCrm\Modules\Identity\Application\Ports\PasswordResetRepository;
use FlexCrm\Modules\Identity\Application\Ports\PersonalAccessTokenRepository;
use FlexCrm\Modules\Identity\Application\Ports\RegistrationDelivery;
use FlexCrm\Modules\Identity\Application\Ports\RegistrationRepository;
use FlexCrm\Modules\Identity\Application\Ports\RevocationNotifier;
use FlexCrm\Modules\Identity\Application\Ports\RevocationRepository;
use FlexCrm\Modules\Identity\Application\Ports\SessionRepository;
use FlexCrm\Modules\Identity\Application\Ports\TransactionManager;
use FlexCrm\Modules\Identity\Application\Ports\TwoFactorProvider;
use FlexCrm\Modules\Identity\Application\Ports\TwoFactorRepository;
use FlexCrm\Modules\Identity\Contracts\RevocationProof;
use FlexCrm\Modules\Identity\Contracts\SignedIdentityTokens;
use FlexCrm\Modules\Identity\Contracts\SigningKeys;
use FlexCrm\Modules\Identity\Infrastructure\Adapters\Argon2PasswordHasher;
use FlexCrm\Modules\Identity\Infrastructure\Adapters\FortifyTwoFactorProvider;
use FlexCrm\Modules\Identity\Infrastructure\Adapters\LaravelPasswordResetDelivery;
use FlexCrm\Modules\Identity\Infrastructure\Adapters\LaravelRegistrationDelivery;
use FlexCrm\Modules\Identity\Infrastructure\Adapters\OutboxIdentityEventPublisher;
use FlexCrm\Modules\Identity\Infrastructure\Adapters\PostgresTransactionManager;
use FlexCrm\Modules\Identity\Infrastructure\Adapters\RedisRevocationNotifier;
use FlexCrm\Modules\Identity\Infrastructure\Adapters\SystemClock;
use FlexCrm\Modules\Identity\Infrastructure\Adapters\UuidV7Generator;
use FlexCrm\Modules\Identity\Infrastructure\Repositories\PostgresIdentityRepository;
use FlexCrm\Modules\Identity\Infrastructure\Repositories\PostgresImpersonationRepository;
use FlexCrm\Modules\Identity\Infrastructure\Repositories\PostgresInvitationRepository;
use FlexCrm\Modules\Identity\Infrastructure\Repositories\PostgresMembershipRepository;
use FlexCrm\Modules\Identity\Infrastructure\Repositories\PostgresPasswordResetRepository;
use FlexCrm\Modules\Identity\Infrastructure\Repositories\PostgresPersonalAccessTokenRepository;
use FlexCrm\Modules\Identity\Infrastructure\Repositories\PostgresRegistrationRepository;
use FlexCrm\Modules\Identity\Infrastructure\Repositories\PostgresRevocationRepository;
use FlexCrm\Modules\Identity\Infrastructure\Repositories\PostgresSessionRepository;
use FlexCrm\Modules\Identity\Infrastructure\Repositories\PostgresTwoFactorRepository;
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

        $app->singleton(Clock::class, SystemClock::class);
        $app->singleton(IdGenerator::class, UuidV7Generator::class);
        $app->singleton(PasswordHasher::class, Argon2PasswordHasher::class);
        $app->singleton(TransactionManager::class, PostgresTransactionManager::class);
        $app->singleton(IdentityEventPublisher::class, OutboxIdentityEventPublisher::class);
        $app->singleton(RevocationNotifier::class, RedisRevocationNotifier::class);
        $app->singleton(PasswordResetDelivery::class, LaravelPasswordResetDelivery::class);
        $app->singleton(RegistrationDelivery::class, LaravelRegistrationDelivery::class);
        $app->singleton(TwoFactorProvider::class, FortifyTwoFactorProvider::class);

        $app->singleton(IdentityRepository::class, PostgresIdentityRepository::class);
        $app->singleton(MembershipRepository::class, PostgresMembershipRepository::class);
        $app->singleton(RevocationRepository::class, PostgresRevocationRepository::class);
        $app->singleton(SessionRepository::class, PostgresSessionRepository::class);
        $app->singleton(ImpersonationRepository::class, PostgresImpersonationRepository::class);
        $app->singleton(InvitationRepository::class, PostgresInvitationRepository::class);
        $app->singleton(PersonalAccessTokenRepository::class, PostgresPersonalAccessTokenRepository::class);
        $app->singleton(PasswordResetRepository::class, PostgresPasswordResetRepository::class);
        $app->singleton(RegistrationRepository::class, PostgresRegistrationRepository::class);
        $app->singleton(TwoFactorRepository::class, PostgresTwoFactorRepository::class);
    }
}
