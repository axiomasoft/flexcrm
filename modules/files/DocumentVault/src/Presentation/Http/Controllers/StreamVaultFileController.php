<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Presentation\Http\Controllers;

use Closure;
use FlexCrm\Modules\DocumentVault\Application\Services\SegmentedSecretStreamCipher;
use FlexCrm\Modules\DocumentVault\Domain\Contracts\DriveRepository;
use FlexCrm\Modules\DocumentVault\Domain\Contracts\NodeRepository;
use FlexCrm\Modules\DocumentVault\Domain\Guards\FlexCrmDrivePermissionGuard;
use FlexCrm\Modules\DocumentVault\Domain\Problems\DocumentVaultProblems;
use FlexCrm\Modules\DocumentVault\Presentation\Http\Middleware\EnforceAppSeat;
use FlexCrm\Modules\DocumentVault\Presentation\Http\Middleware\EnsureScopeContext;
use FlexCrm\Modules\DocumentVault\Presentation\Http\Middleware\IdleTxGuard;
use FlexCrm\Sdk\Operations\OperationContext;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Presentation HTTP controller for `GET /api/v1/files/nodes/{nodeId}/download` (`S04`).
 */
final readonly class StreamVaultFileController
{
    public function __construct(
        private NodeRepository $nodes,
        private DriveRepository $drives,
        private SegmentedSecretStreamCipher $cipher = new SegmentedSecretStreamCipher(),
        private FlexCrmDrivePermissionGuard $permissionGuard = new FlexCrmDrivePermissionGuard(),
        private ?DatabaseManager $database = null,
    ) {}

    /**
     * @param Closure(string): string $dekUnwrapper
     * @param Closure(string): resource $s3Reader
     */
    public function download(
        Request $request,
        string $nodeId,
        Closure $dekUnwrapper,
        Closure $s3Reader,
        ?OperationContext $contextOverride = null,
    ): Response {
        $db = $this->database?->connection('pgsql');
        IdleTxGuard::assertZeroTransactions($db);
        EnforceAppSeat::assertAuthorized($request);

        $ctx = $contextOverride ?? EnsureScopeContext::toOperationContext($request);
        $companyId = $ctx->activeCompanyId?->value ?? throw DocumentVaultProblems::fromCode('scope_required', 403);

        $node = $this->nodes->findById($ctx->accountId->value, $companyId, $nodeId);
        if ($node === null) {
            throw DocumentVaultProblems::fromCode('node_not_found', 404);
        }

        $drive = $this->drives->findById($ctx->accountId->value, $companyId, (string) $node['drive_id']);
        if ($drive === null) {
            throw DocumentVaultProblems::fromCode('drive_not_found', 404);
        }

        $referrerEntityType = $request->headers->get('FlexCrm-Referrer-Entity-Type');
        if (is_string($referrerEntityType) && $referrerEntityType === '') {
            $referrerEntityType = null;
        }

        $this->permissionGuard->assertPersonalDriveIsolation(
            $drive,
            $ctx,
            is_string($referrerEntityType) ? $referrerEntityType : null,
        );
        $this->permissionGuard->assertCanReadNode($node, $ctx, $drive, 'download');

        $dekWrapped = (string) ($node['dek_wrapped'] ?? '');
        if ($dekWrapped === '') {
            throw DocumentVaultProblems::fromCode('blob_not_found', 404);
        }

        $identity = (string) ($node['crypto_identity'] ?? sprintf('%s:%s:%s', $ctx->accountId->value, $companyId, $nodeId));
        $storageKey = (string) ($node['storage_key'] ?? '');
        $partEntries = self::resolvePartEntries($node, $storageKey);
        $mimeType = (string) ($node['mime_type'] ?? 'application/octet-stream');
        $dek = $dekUnwrapper($dekWrapped);

        IdleTxGuard::assertZeroTransactions($db);

        return new StreamedResponse(
            function () use ($db, $identity, $dek, $partEntries, $s3Reader): void {
                $out = fopen('php://output', 'wb');
                if ($out === false) {
                    sodium_memzero($dek);
                    throw DocumentVaultProblems::fromCode('stream_unavailable', 503, retryable: true);
                }

                try {
                    foreach ($partEntries as $part) {
                        $partIdentity = $part['offset'] === 0 ? $identity : $identity.'|part:'.$part['offset'];
                        IdleTxGuard::assertZeroTransactions($db);
                        $cipherStream = $s3Reader($part['key']);
                        if (! is_resource($cipherStream)) {
                            throw DocumentVaultProblems::fromCode('blob_not_found', 404);
                        }
                        try {
                            IdleTxGuard::assertZeroTransactions($db);
                            $_ = $this->cipher->decryptStream($cipherStream, $out, $partIdentity, $dek);
                        } finally {
                            fclose($cipherStream);
                        }
                    }
                } finally {
                    sodium_memzero($dek);
                    fclose($out);
                }
            },
            200,
            [
                'Content-Type' => $mimeType,
                'Cache-Control' => 'private, no-store',
                'X-Content-Type-Options' => 'nosniff',
                'Content-Security-Policy' => "default-src 'none'; sandbox",
            ],
        );
    }

    /**
     * @param array<string, mixed> $node
     * @return non-empty-list<array{key: string, offset: int}>
     */
    private static function resolvePartEntries(array $node, string $storageKey): array
    {
        if (isset($node['part_storage_entries']) && is_array($node['part_storage_entries']) && $node['part_storage_entries'] !== []) {
            $entries = [];
            foreach ($node['part_storage_entries'] as $entry) {
                if (! is_array($entry) || ! isset($entry['key'], $entry['offset']) || ! is_string($entry['key']) || ! is_int($entry['offset'])) {
                    throw DocumentVaultProblems::fromCode('blob_not_found', 404);
                }
                $entries[] = ['key' => $entry['key'], 'offset' => $entry['offset']];
            }

            return $entries;
        }

        if (str_starts_with($storageKey, 'vaulter-parts:')) {
            $decoded = json_decode(substr($storageKey, strlen('vaulter-parts:')), true);
            if (! is_array($decoded) || $decoded === []) {
                throw DocumentVaultProblems::fromCode('blob_not_found', 404);
            }
            $entries = [];
            foreach ($decoded as $entry) {
                if (! is_array($entry) || ! isset($entry['key'], $entry['offset']) || ! is_string($entry['key']) || $entry['key'] === '' || ! is_int($entry['offset']) || $entry['offset'] < 0) {
                    throw DocumentVaultProblems::fromCode('blob_not_found', 404);
                }
                $entries[] = ['key' => $entry['key'], 'offset' => $entry['offset']];
            }

            return $entries;
        }

        if (isset($node['part_storage_keys']) && is_array($node['part_storage_keys']) && $node['part_storage_keys'] !== []) {
            $entries = [];
            foreach ($node['part_storage_keys'] as $index => $key) {
                if (! is_string($key) || $key === '') {
                    throw DocumentVaultProblems::fromCode('blob_not_found', 404);
                }
                $offset = preg_match('/\/part-([0-9]+)\.enc\z/', $key, $m) === 1 ? (int) $m[1] : $index;
                $entries[] = ['key' => $key, 'offset' => $offset];
            }

            return $entries;
        }

        if ($storageKey === '') {
            throw DocumentVaultProblems::fromCode('blob_not_found', 404);
        }

        return [['key' => $storageKey, 'offset' => 0]];
    }
}
