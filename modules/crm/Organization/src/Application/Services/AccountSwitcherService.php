<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Application\Services;

use FlexCrm\Modules\Organization\Domain\Problems\OrganizationProblems;
use FlexCrm\Modules\Organization\Application\Ports\ControlPlaneSessionClient;

final readonly class AccountSwitcherService
{
    public function __construct(private ControlPlaneSessionClient $client) {}

    /**
     * @param  array<string, string>  $headers
     * @return array{accounts: list<array<string, mixed>>}
     */
    public function accounts(array $headers): array
    {
        $this->client->refuseInsideTransaction();
        $result = $this->client->request('GET', 'accounts', $headers);

        return ['accounts' => array_map(
            static fn (array $membership): array => array_intersect_key(
                $membership,
                array_flip(['account_id', 'slug', 'display_name', 'status', 'last_company_id']),
            ),
            $result['accounts'] ?? throw OrganizationProblems::fromCode('control_plane_unavailable', 503, true),
        )];
    }

    /**
     * @param  array<string, string>  $headers
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function switchAccount(array $headers, string $key, array $input): array
    {
        $this->client->refuseInsideTransaction();
        $result = $this->client->request('POST', 'switch-account', $headers + ['Idempotency-Key' => $key], $input);
        if (($result['account_id'] ?? null) !== $input['account_id']
            || ($result['expires_in'] ?? null) !== 45
            || !is_string($result['assertion'] ?? null)) {
            throw OrganizationProblems::fromCode('control_plane_unavailable', 503, true);
        }

        return [
            'account_id' => $result['account_id'],
            'company_id' => $result['company_id'] ?? null,
            'expires_in' => 45,
            'assertion' => $result['assertion'],
        ];
    }
}
