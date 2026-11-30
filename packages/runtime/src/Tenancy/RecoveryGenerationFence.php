<?php

declare(strict_types=1);

namespace FlexChassis\Runtime\Tenancy;

use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tenant\Exceptions\TenantFailure;

final class RecoveryGenerationFence extends TenantFailure implements HttpExceptionInterface
{
    public const string CODE = 'FENCED_RECOVERY_GENERATION';

    private function __construct()
    {
        parent::__construct('unavailable');
        $this->message = self::CODE;
    }

    public static function assertMatches(mixed $expected, mixed $observed): void
    {
        if (!is_string($expected) || preg_match('/\A[0-9a-f]{32}\z/', $expected) !== 1
            || !is_string($observed) || !hash_equals($expected, $observed)) {
            self::reject();
        }
    }

    public static function reject(): never
    {
        throw new self();
    }

    public function render(): JsonResponse
    {
        return new JsonResponse(['code' => self::CODE], $this->getStatusCode());
    }

    public function getStatusCode(): int
    {
        return 503;
    }

    public function getHeaders(): array
    {
        return [];
    }
}
