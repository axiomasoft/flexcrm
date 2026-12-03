<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Infrastructure\Consent;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexCrm\Modules\Sales\Application\Consent\Ports\UnsubscribeTokenResolver;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;
use FlexCrm\Modules\Sales\Infrastructure\Consumers\CrmTenantSelection;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Support\Str;
use JsonException;
use Tenant\Data\Context\Selection;

final readonly class EncryptedUnsubscribeTokens implements UnsubscribeTokenResolver
{
    public const string TOKEN_PATTERN = '[A-Za-z0-9_-]{32,1024}';
    public const string PATH = '/api/v1/crm/unsubscribe/';

    public function __construct(
        private Encrypter $encryption,
        private ScopedDatabasePort $database,
        private CrmTenantSelection $selections,
    ) {}

    public function issue(string $recipientId, string $listId): string
    {
        if (!Str::isUuid($recipientId) || !Str::isUuid($listId)) {
            throw SalesProblems::invalidInput();
        }
        // Read only the trusted scope established for the caller. Encryption is after commit.
        $scope = $this->database->run($this->database->scope(...));
        if ($scope->scopeId === null || $scope->scopeMode->isSystem()
            || $scope->actorId === null || $scope->activeRoleId === null || $scope->activeRoleSlug === null) {
            throw SalesProblems::fromCode('authorization_denied', 403, 'Unsubscribe tokens require a company and actor.');
        }
        $encrypted = $this->encryption->encryptString(json_encode([
            'crm.unsubscribe.v1', $scope->accountId, $scope->incarnation, $scope->scopeId,
            $scope->actorId, $scope->activeRoleId, $scope->activeRoleSlug, strtolower($recipientId),
            strtolower($listId), time() + 90 * 86400,
        ], JSON_THROW_ON_ERROR));

        return rtrim(strtr($encrypted, '+/', '-_'), '=');
    }

    public function admit(string $token): ?Selection
    {
        $claims = $this->claims($token);
        if ($claims === null) {
            return null;
        }
        [, $account, $incarnation, $company, $actor, $role, $roleSlug] = $claims;

        return $this->selections->resolve($account, [
            'companyId' => $company, 'companyMode' => 'scoped', 'actorId' => $actor,
            'activeRoleId' => $role, 'activeRoleSlug' => $roleSlug, 'orgEpoch' => '0',
        ], $incarnation);
    }

    public function resolve(string $token): ?array
    {
        $claims = $this->claims($token);
        if ($claims === null) {
            return null;
        }
        [, $account, $incarnation, $company, $actor, $role, $roleSlug, $recipient, $list] = $claims;
        $scope = $this->database->run($this->database->scope(...));
        if ($scope->scopeMode->value !== 'scoped' || [$account, $incarnation, $company, $actor, $role, $roleSlug] !== [
            $scope->accountId, $scope->incarnation, $scope->scopeId, $scope->actorId,
            $scope->activeRoleId, $scope->activeRoleSlug,
        ]) {
            return null;
        }

        return ['recipient_id' => $recipient, 'list_id' => $list];
    }

    private function claims(string $token): ?array
    {
        if (!preg_match('/\A'.self::TOKEN_PATTERN.'\z/', $token)) {
            return null;
        }
        try {
            $data = json_decode($this->encryption->decryptString(strtr($token, '-_', '+/')), true, flags: JSON_THROW_ON_ERROR);
        } catch (DecryptException|JsonException) {
            return null;
        }

        return is_array($data) && array_is_list($data) && count($data) === 10
            && $data[0] === 'crm.unsubscribe.v1' && is_int($data[9]) && $data[9] >= time()
            ? $data : null;
    }
}
