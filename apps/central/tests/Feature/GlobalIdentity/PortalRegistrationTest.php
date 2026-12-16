<?php

declare(strict_types=1);

namespace FlexCrm\ControlPlane\Tests\Feature\GlobalIdentity;

use FlexCrm\Modules\Identity\Application\Actions\DeliverRegistrationAction;
use FlexCrm\Modules\Identity\Application\Ports\RegistrationDelivery;
use FlexCrm\Modules\Identity\Infrastructure\RegistrationVerificationMail;
use FlexChassis\Kernel\Problem\DomainProblem;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/IdentityInvariantsH1H4Test.php';

final class PortalRegistrationTest extends TestCase
{
    private const string MIGRATION = '2026_12_16_000003_create_identity_registration_challenges.php';
    private const string EMAIL = 'new-owner@example.test';

    #[Group('identity-integration')]
    public function test_email_proof_creates_an_identity_that_can_log_into_an_empty_cabinet(): void
    {
        IdentityFeatureHarness::with(function (IdentityFeatureHarness $fixture): void {
            Notification::fake();
            $fixture->app->make('config')->set('mail.default', 'log');
            $fixture->app->make('config')->set('mail.mailers.log.transport', 'log');
            try {
                $fixture->app->make(RegistrationDelivery::class)->send(self::EMAIL, str_repeat('a', 64));
                self::fail('A registration proof must not be sent over the log mailer.');
            } catch (DomainProblem $error) {
                self::assertSame('identity.registration_delivery_unavailable', $error->errorCode);
            }
            $fixture->app->make('config')->set('mail.default', 'smtp');
            $fixture->app->make('config')->set('mail.mailers.smtp.transport', 'smtp');
            $start = $fixture->call('POST', '/api/v1/auth/register', ['email' => self::EMAIL], spa: false);
            self::assertSame(202, $start->getStatusCode(), $start->getContent());
            self::assertSame(['status' => 'accepted'], $fixture->body($start));
            self::assertSame(0, $fixture->db->table('identity.cp_identities')->where('primary_email', self::EMAIL)->count());
            Notification::assertNothingSent();

            $worker = $fixture->app->make(DeliverRegistrationAction::class);
            self::assertTrue($worker->execute());
            self::assertFalse($worker->execute());
            $link = null;
            Notification::assertSentOnDemand(RegistrationVerificationMail::class, function ($mail, array $channels, $notifiable) use (&$link): bool {
                $link = $mail->toMail($notifiable)->actionUrl;

                return $channels === ['mail'] && $notifiable->routes['mail'] === self::EMAIL;
            });
            self::assertIsString($link);
            self::assertStringStartsWith('https://flex1.ru/verify-email#token=', $link);
            $token = substr((string) parse_url($link, PHP_URL_FRAGMENT), strlen('token='));
            $challenge = $fixture->db->table('identity.cp_registration_challenges')->first();
            self::assertSame(hash('sha256', $token), $challenge->token_digest);
            self::assertStringNotContainsString($token, $challenge->ciphertext);
            self::assertStringNotContainsString(self::EMAIL, $challenge->ciphertext);

            $verification = self::credentials($token);
            $queryProof = $fixture->call('POST', '/api/v1/auth/verify-email?token='.$token, array_diff_key($verification, ['token' => true]), spa: false);
            self::assertSame(422, $queryProof->getStatusCode());
            $verified = $fixture->call('POST', '/api/v1/auth/verify-email', $verification, spa: false);
            self::assertSame(201, $verified->getStatusCode(), $verified->getContent());
            self::assertSame(['status' => 'email_verified'], $fixture->body($verified));
            $identity = $fixture->db->table('identity.cp_identities')->where('primary_email', self::EMAIL)->first();
            self::assertNotNull($identity->email_verified_at);
            self::assertSame('New portal owner', $identity->full_name);
            self::assertStringStartsWith('$argon2id$', $identity->password_hash);
            self::assertNull($fixture->db->table('identity.cp_registration_challenges')->value('ciphertext'));
            $replay = $fixture->call('POST', '/api/v1/auth/verify-email', $verification, spa: false);
            self::assertSame(422, $replay->getStatusCode(), $replay->getContent());
            self::assertSame('registration_token_invalid', $fixture->body($replay)['legacy_error_code']);

            $login = $fixture->login(self::EMAIL, IdentityFeatureHarness::PASSWORD);
            self::assertSame($identity->id, $login['identity_id']);
            self::assertSame([], $login['accounts']);
            $session = $fixture->db->table('identity.cp_idp_sessions')->where('identity_id', $identity->id)->first();
            self::assertNull($session->active_account_id);
            self::assertNull($session->active_company_id);
        }, additionalMigrations: [self::MIGRATION]);
    }

    #[Group('identity-integration')]
    public function test_expired_proof_and_email_ownership_changes_cannot_claim_an_identity(): void
    {
        IdentityFeatureHarness::with(function (IdentityFeatureHarness $fixture): void {
            Notification::fake();
            $knownEmail = 'existing-owner@example.test';
            $start = $fixture->call('POST', '/api/v1/auth/register', ['email' => $knownEmail], spa: false);
            self::assertSame(202, $start->getStatusCode());
            $jobs = $fixture->db->table('identity.cp_registration_challenges');
            $delivery = $fixture->app->make(RegistrationDelivery::class);
            $token = $delivery->decrypt($jobs->value('ciphertext'))['token'];
            $existing = $fixture->identity(strtoupper($knownEmail));
            $originalHash = $fixture->db->table('identity.cp_identities')->where('id', $existing)->value('password_hash');

            $collision = $fixture->call('POST', '/api/v1/auth/verify-email', self::credentials($token), spa: false);
            self::assertSame(422, $collision->getStatusCode(), $collision->getContent());
            self::assertSame('registration_token_invalid', $fixture->body($collision)['legacy_error_code']);
            self::assertSame(1, $fixture->db->table('identity.cp_identities')->where('email_normalized', $knownEmail)->count());
            self::assertSame($originalHash, $fixture->db->table('identity.cp_identities')->where('id', $existing)->value('password_hash'));

            $known = $fixture->call('POST', '/api/v1/auth/register', ['email' => strtoupper($knownEmail)], spa: false);
            $unknown = $fixture->call('POST', '/api/v1/auth/register', ['email' => self::EMAIL], spa: false);
            self::assertSame(202, $known->getStatusCode());
            self::assertSame($known->getContent(), $unknown->getContent());
            $worker = $fixture->app->make(DeliverRegistrationAction::class);
            self::assertTrue($worker->execute());
            Notification::assertNothingSent();
            $challenge = (clone $jobs)->whereNull('consumed_at')->first();
            $token = $delivery->decrypt($challenge->ciphertext)['token'];
            (clone $jobs)->where('id', $challenge->id)->update(['expires_at' => now()->subMinute()]);
            $expired = $fixture->call('POST', '/api/v1/auth/verify-email', self::credentials($token), spa: false);
            self::assertSame(422, $expired->getStatusCode(), $expired->getContent());
            self::assertSame('registration_token_invalid', $fixture->body($expired)['legacy_error_code']);
            $worker->pruneExpired();
            self::assertFalse((clone $jobs)->where('id', $challenge->id)->exists());
            self::assertSame(0, $fixture->db->table('identity.cp_identities')->where('primary_email', self::EMAIL)->count());
        }, additionalMigrations: [self::MIGRATION]);
    }

    /** @return array<string, string> */
    private static function credentials(string $token): array
    {
        return [
            'token' => $token,
            'full_name' => 'New portal owner',
            'password' => IdentityFeatureHarness::PASSWORD,
            'password_confirmation' => IdentityFeatureHarness::PASSWORD,
        ];
    }
}
