<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Infrastructure\Wire;

use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Runtime\Wire\MountedWireKeys;
use FlexChassis\Wire\Client\{CurlWireTransport, WireClient, WireDeadlineBudget, WireTransportInterface};
use FlexChassis\Wire\Signing\{WireContext, WireSigner};
use FlexChassis\Wire\{WireOperation, WireOutcome, WireProtocol, WireRequest, WireResponse};
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Throwable;

class ResolveFilesPointerClient
{
    public function __construct(private readonly DatabaseManager $database, private readonly Request $request) {}

    public function resolve(MessengerAccess $access, string $operation, array $binding): array
    {
        $body = ['nodeId' => $binding['node_id'], 'purpose' => 'message_attachment', 'mode' => $binding['link_mode']];
        if ($binding['link_mode'] === 'pin') {
            $body['revisionId'] = $binding['revision_id'];
        }
        $receipt = $this->call($access, $operation, false, $body);
        if (($receipt['scan'] ?? null) !== 'clean' || !Str::isUuid($receipt['pointerRef'] ?? '')
            || !Str::isUuid($receipt['revisionId'] ?? '') || !in_array($receipt['revisionKind'] ?? null, ['file', 'document'], true)
            || (isset($body['revisionId']) && $receipt['revisionId'] !== $body['revisionId'])
            || (isset($binding['revision_kind']) && $receipt['revisionKind'] !== $binding['revision_kind'])
            || !is_string($receipt['expiresAt'] ?? '') || strtotime($receipt['expiresAt']) <= time()) {
            throw self::denied();
        }

        return $receipt;
    }

    protected function call(MessengerAccess $access, string $operation, bool $retain, array $body): array
    {
        $token = $this->request->bearerToken();
        if (!is_string($token) || $token === '' || $access->wireClaims === null
            || $this->request->attributes->get(MessengerAccess::class) !== $access) {
            throw self::denied();
        }
        try {
            $headers = MessengerWire::headers();
            $directory = config('messenger.wire_key_directory') ?: getenv('MESSENGER_WIRE_KEY_DIR')
                ?: getenv('COMMS_WIRE_KEY_DIR') ?: '/run/secrets/messenger/wire';
            $keys = new MountedWireKeys(new FileSecrets($directory));
            $crm = (string) getenv('FLEXCRM_CRM_WIRE_ORIGIN');
            $files = (string) getenv('FLEXCRM_FILES_WIRE_ORIGIN');
            if (!str_starts_with($crm, 'https://') || !str_starts_with($files, 'https://')) {
                throw new \RuntimeException('HTTPS required.');
            }
            $transport = new CurlWireTransport(['crm' => $crm, 'files' => $files], static function (string $url) use ($crm) {
                $ca = str_starts_with($url, $crm.'/') ? getenv('FLEXCRM_CRM_WIRE_CA') : getenv('FLEXCRM_FILES_WIRE_CA');
                if (!is_string($ca) || !str_starts_with($ca, '/') || !is_file($ca)) {
                    return false;
                }
                $curl = curl_init($url);

                return $curl && curl_setopt_array($curl, [CURLOPT_CAINFO => $ca, CURLOPT_MAXFILESIZE => 8192]) ? $curl : false;
            });
            $signed = new class($transport, new WireSigner($keys), $token) implements WireTransportInterface {
                public function __construct(private WireTransportInterface $transport, private WireSigner $signer, private string $token) {}

                public function send(WireRequest $request, string $audienceCell, int $timeoutMs): WireResponse
                {
                    $budget = WireDeadlineBudget::start($timeoutMs);
                    $challenge = (new JcsCanonicalizer())->canonicalizeValue((object) [
                        'issuer' => 'messenger', 'audience' => 'crm', 'path' => $request->path,
                        'context' => $request->header('FlexCrm-Context'), 'signature' => $request->header('FlexCrm-Context-Sig'),
                        'operation_id' => $request->header('FlexCrm-Operation-Id'), 'credential_sha256' => hash('sha256', $this->token),
                    ]);
                    $proof = $this->transport->send(new WireRequest('POST', '/internal/v1/access/files-drive-admission', [
                        'Authorization' => 'Bearer '.$this->token, 'Content-Type' => 'application/json',
                        'FlexCrm-Admission-Sig' => $this->signer->sign('messenger', "flexcrm:files-drive:wire:v1\n".$challenge),
                    ], $challenge), 'crm', $timeoutMs);
                    $signature = $proof->headers['flexcrm-admission-sig'] ?? [];
                    if (in_array($proof->status, [401, 403, 404], true)) {
                        throw ResolveFilesPointerClient::denied();
                    }
                    if ($proof->status !== 200 || strlen($proof->body) > 4096 || $proof->body === '' || count($signature) !== 1) {
                        throw new \RuntimeException('Admission unavailable.');
                    }
                    $remaining = $budget->remainingMs();
                    WireDeadlineBudget::admitInbound($remaining);

                    return $this->transport->send(new WireRequest($request->method, $request->path, $request->headers + [
                        'FlexCrm-Admission' => sodium_bin2base64($proof->body, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING),
                        'FlexCrm-Admission-Sig' => $signature[0],
                    ], $request->body), $audienceCell, $remaining);
                }
            };
            $client = new WireClient(new WireProtocol($headers, $keys), $signed, $this->database->getConnections(...));
            $context = WireContext::fromClaims(array_replace($access->wireClaims, ['audience_cell' => 'files']), $headers);
            $spec = $retain
                ? new WireOperation('files.revisions.retain', 'POST', '/internal/v1/files/revisions/retain')
                : new WireOperation('files.nodes.resolve_pointer_wire', 'POST', '/internal/v1/files/nodes/resolve-pointer', mutation: false);
            $elapsed = max(0, (int) (microtime(true) * 1000) - $access->wireClaims['issued_at_unix_ms']);
            $budget = WireDeadlineBudget::start(max(0, min(3000, $access->scope->statementTimeoutMs ?? 3000) - $elapsed));
            $result = $client->call($spec, $context, $operation, $retain ? 'attachment:retain:'.$operation : null,
                json_encode($body, JSON_THROW_ON_ERROR), budget: $budget)->result;
            if ($result->outcome === WireOutcome::Applied && $result->status === 200 && $result->data !== null) {
                return (array) $result->data;
            }
            if ($result->status === 409) {
                throw new DomainProblem(ProblemCategory::Conflict, 'messenger.attachment_revision_changed', 'Revision changed.');
            }
            if ($result->status >= 400 && $result->status < 500 && !in_array($result->status, [408, 429], true)) {
                throw self::denied();
            }
        } catch (DomainProblem $failure) {
            throw $failure;
        } catch (Throwable) {
            // No diagnostics containing the assertion or the original credential leave this boundary.
        }

        throw new DomainProblem(ProblemCategory::Unavailable, 'messenger.attachment_authority_unavailable', 'Files unavailable.', retryable: true);
    }

    public static function denied(): DomainProblem
    {
        return new DomainProblem(ProblemCategory::Authorization, 'messenger.attachment_access_denied', 'Attachment access denied.');
    }
}
