<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Identity\Application\Actions;

use FlexCrm\Modules\Identity\Application\Ports\Clock;
use FlexCrm\Modules\Identity\Application\Ports\PasswordHasher;
use FlexCrm\Modules\Identity\Application\Ports\RegistrationDelivery;
use FlexCrm\Modules\Identity\Application\Ports\RegistrationRepository;
use FlexCrm\Modules\Identity\Application\Ports\TransactionManager;
use FlexCrm\Modules\Identity\Domain\Problems\IdentityProblems;
use SensitiveParameter;

final readonly class VerifyRegistrationAction
{
    public function __construct(
        private TransactionManager $transactions,
        private RegistrationRepository $registrations,
        private RegistrationDelivery $delivery,
        private PasswordHasher $hasher,
        private Clock $clock,
    ) {}

    public function execute(#[SensitiveParameter] string $token, string $fullName, #[SensitiveParameter] string $password): void
    {
        if (preg_match('/\A[0-9a-f]{64}\z/', $token) !== 1) {
            throw IdentityProblems::forCode('registration_token_invalid', 422);
        }
        $fullName = trim($fullName);
        if ($fullName === '' || preg_match('/\p{Cc}/u', $fullName) !== 0) {
            throw IdentityProblems::validationFailed();
        }
        $digest = hash('sha256', $token);
        $passwordHash = $this->hasher->hash($password);
        $verified = $this->transactions->transaction(function () use ($token, $digest, $fullName, $passwordHash): bool {
            $now = $this->clock->now();
            $challenge = $this->registrations->lockUnredeemed($digest, $now);
            if ($challenge === null) {
                return false;
            }
            $payload = $this->delivery->decrypt($challenge['ciphertext']);
            if (!hash_equals($payload['token'], $token)) {
                return false;
            }
            $created = $this->registrations->createVerified($payload['email'], $fullName, $passwordHash, $now);
            $this->registrations->consume($challenge['id'], $now);

            return $created;
        });
        if (!$verified) {
            throw IdentityProblems::forCode('registration_token_invalid', 422);
        }
    }
}
