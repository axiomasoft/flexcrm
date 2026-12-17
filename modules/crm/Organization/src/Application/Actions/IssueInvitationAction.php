<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Application\Actions;

use FlexCrm\Modules\Organization\Domain\Problems\OrganizationProblems;
use FlexCrm\Modules\Organization\Application\Ports\IdentityWireGateway;
use FlexCrm\Modules\Organization\Application\Ports\OrgInvitationRepository;
use FlexCrm\Modules\Organization\Domain\OrgIdentifier;

final readonly class IssueInvitationAction
{
    public function __construct(
        private IdentityWireGateway $gateway,
        private OrgInvitationRepository $invitations,
    ) {}

    /**
     * @param  array<string, mixed>  $claims
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function execute(array $claims, string $operation, array $input): array
    {
        return $this->gateway->issueInvitation($claims, $operation, [
            'company_id' => $claims['company_id'],
            'delivery_email' => $input['delivery_email'],
            'target_role_id' => $input['target_role_id'],
            'invited_by_identity_id' => $claims['actor_id'],
            'expires_in_seconds' => $input['expires_in_seconds'],
        ]);
    }

    /**
     * @param  array<string, mixed>  $claims
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $receipt
     * @return array{id: string, company_id: string, status: string, expires_at: string}
     */
    public function store(array $claims, array $input, array $receipt): array
    {
        $id = $receipt['invitation_id'] ?? null;
        $expiresAt = $receipt['expires_at'] ?? null;
        $hash = $receipt['token_hash'] ?? null;
        if (is_string($receipt['invitation_token'] ?? null)) {
            $hash = self::tokenHash($receipt['invitation_token']);
        }
        if (!is_string($id) || !OrgIdentifier::isUuidV7($id) || !is_string($expiresAt)
            || strtotime($expiresAt) === false || !is_string($hash) || preg_match('/\A[0-9a-f]{64}\z/', $hash) !== 1) {
            throw OrganizationProblems::fromCode('invitation_receipt_incomplete', 503, true);
        }

        $this->invitations->insertInvitation(
            $id,
            (string) $claims['company_id'],
            mb_strtolower(trim((string) $input['delivery_email'])),
            $hash,
            (string) $input['target_role_id'],
            isset($input['department_id']) && is_string($input['department_id']) ? $input['department_id'] : null,
            (string) $claims['actor_id'],
            $expiresAt,
        );

        return ['id' => $id, 'company_id' => (string) $claims['company_id'], 'status' => 'pending', 'expires_at' => $expiresAt,
            'delivery_status' => 'unconfirmed'];
    }

    public static function tokenHash(string $token): string
    {
        return hash('sha256', $token);
    }
}
