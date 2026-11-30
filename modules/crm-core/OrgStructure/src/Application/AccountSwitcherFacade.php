<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OrgStructure\Application;

use FlexChassis\Wire\WireError;
use FlexCrm\Modules\OrgStructure\Infrastructure\Wire\ControlPlaneIdentityWireClient;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;

final readonly class AccountSwitcherFacade
{
    public function __construct(
        private ControlPlaneIdentityWireClient $wire,
        private Factory $http,
        private Repository $config,
    ) {}

    public function accounts(array $headers): array
    {
        $result = $this->request('GET', 'accounts', $headers);

        return ['accounts' => array_map(
            static fn (array $membership): array => array_intersect_key($membership,
                array_flip(['account_id', 'slug', 'display_name', 'status', 'last_company_id'])),
            $result['accounts'] ?? throw self::unavailable(),
        )];
    }

    public function switchAccount(array $headers, string $key, array $input): array
    {
        $result = $this->request('POST', 'switch-account', $headers + ['Idempotency-Key' => $key], $input);
        if (($result['account_id'] ?? null) !== $input['account_id'] || ($result['expires_in'] ?? null) !== 45
            || !is_string($result['assertion'] ?? null)) {
            throw self::unavailable();
        }

        return ['account_id' => $result['account_id'], 'company_id' => $result['company_id'] ?? null,
            'expires_in' => 45, 'assertion' => $result['assertion']];
    }

    private function request(string $method, string $path, array $headers, ?array $body = null): array
    {
        $this->wire->refuseInsideTransaction();
        $origin = $this->config->get('org_structure.control_plane_auth_origin', getenv('FLEXCRM_CONTROL_PLANE_AUTH_ORIGIN') ?: null);
        if (!is_string($origin) || preg_match('#\Ahttps://[a-z0-9.-]+(?::[0-9]{1,5})?\z#i', $origin) !== 1) {
            throw self::unavailable();
        }

        try {
            $response = $this->http->acceptJson()->asJson()->withoutRedirecting()->connectTimeout(1)->timeout(2)
                ->withHeaders($headers)->send($method, $origin.'/api/v1/auth/'.$path, $body === null ? [] : ['json' => $body]);
        } catch (ConnectionException) {
            throw self::unavailable();
        }
        $result = $response->json();
        if ($response->successful() && is_array($result)) {
            return $result;
        }
        $code = $result['error_code'] ?? null;
        if ($response->clientError() && is_string($code) && preg_match('/\A[a-z][a-z0-9_]{1,95}\z/', $code) === 1) {
            throw new WireError($code, $response->status(), 'Control Plane rejected the session request.');
        }

        throw self::unavailable();
    }

    private static function unavailable(): WireError
    {
        return new WireError('control_plane_unavailable', 503, 'Control Plane could not confirm the session request.', true);
    }
}
