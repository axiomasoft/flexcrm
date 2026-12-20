<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Presentation\Wire;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Wire\Server\WireCall;
use FlexChassis\Wire\WireError;
use FlexChassis\Wire\WireProtocol;
use FlexChassis\Wire\WireResult;
use FlexCrm\Modules\Access\Infrastructure\Repositories\PgAccessAuthorityRepository;
use FlexCrm\Modules\Access\Infrastructure\Wire\CrmWireRoleProof;
use FlexCrm\Modules\Organization\Contracts\AccessProof;
use FlexCrm\Modules\Workflows\Application\Queries\CheckSigningSafeAccessQuery;
use FlexCrm\Modules\Workflows\Infrastructure\Wire\SigningWireAdmission;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Handles `POST /internal/v1/processes/signing/safe-access/check-batch` from Files.
 */
final readonly class CheckSigningSafeAccessWireHandler
{
    public function __construct(
        private ScopedDatabasePort $db,
        private PgAccessAuthorityRepository $authority,
        private WireProtocol $wire,
        private CheckSigningSafeAccessQuery $query,
    ) {}

    #[\NoDiscard]
    public function __invoke(Request $request): Response
    {
        $call = $request->attributes->get(WireCall::class);
        if (!$call instanceof WireCall || $call->operation->name !== SigningWireAdmission::OPERATION) {
            return new Response('', 403, ['Cache-Control' => 'no-store']);
        }

        try {
            if ($call->context->issuerCell !== 'files' || $call->context->audienceCell !== 'crm') {
                throw new WireError('signing_scope_denied', 403, 'Only Files may call safe-access check-batch.');
            }
            [$action, $checks] = self::validatePayload((array) $call->payload());

            $proof = $this->db->run(fn () => CrmWireRoleProof::resolve($this->db->connection(), $this->authority, $call));
            $request->attributes->set(AccessProof::REQUEST_ATTRIBUTE, $proof);

            $evaluated = $this->db->run(function () use ($proof, $action, $checks, $call): array {
                if ($call->deadline->remainingMs() < 1) {
                    throw new WireError('deadline_exceeded', 504, 'Signing safe-access check deadline exceeded.', true);
                }

                return $this->query->evaluate($this->db->connection(), $proof, $action, $checks);
            });

            $result = WireResult::applied((object) ['checks' => $evaluated], 200);
        } catch (Throwable $e) {
            $error = match (true) {
                $e instanceof WireError => $e,
                $e instanceof DomainProblem && $e->httpStatus() < 500 => new WireError('signing_scope_denied', 403, 'Signing safe access denied.'),
                default => new WireError('signing_authority_unavailable', 503, 'Signing authority unavailable.', true),
            };
            $result = $this->wire->failure($error, $call->traceparent);
        } finally {
            $request->attributes->remove(AccessProof::REQUEST_ATTRIBUTE);
        }

        $reply = $this->wire->response($call, $result);

        return new Response($reply->body, $reply->status, $reply->headers + ['Cache-Control' => 'no-store']);
    }

    /**
     * @param array<string, mixed> $input
     * @return array{string, list<array{checkRef: string, sourceRef: array{nodeId: string, revisionKind: 'file'|'document', revisionId: string}, sourceDigest: string, envelopeRef?: string, partyId?: string}>}
     */
    private static function validatePayload(array $input): array
    {
        if (array_diff(array_keys($input), ['action', 'checks']) !== []
            || !in_array($input['action'] ?? null, ['read', 'verify', 'download'], true)
            || !is_array($input['checks'] ?? null)
            || !array_is_list($input['checks'])
            || $input['checks'] === []
            || count($input['checks']) > 50) {
            throw new WireError('invalid_safe_access_input', 422, 'Invalid safe-access batch request.');
        }

        $seen = [];
        $normalized = [];
        foreach ($input['checks'] as $rawItem) {
            $item = is_object($rawItem) ? (array) $rawItem : $rawItem;
            if (!is_array($item)
                || array_diff(array_keys($item), ['checkRef', 'sourceRef', 'sourceDigest', 'envelopeRef', 'partyId']) !== []) {
                throw new WireError('invalid_safe_access_input', 422, 'Invalid safe-access check item.');
            }
            $checkRef = $item['checkRef'] ?? null;
            if (!is_string($checkRef) || $checkRef === '' || strlen($checkRef) > 128 || isset($seen[$checkRef])) {
                throw new WireError('invalid_safe_access_input', 422, 'Duplicate or invalid checkRef.');
            }
            $source = is_object($item['sourceRef'] ?? null) ? (array) $item['sourceRef'] : ($item['sourceRef'] ?? null);
            if (!is_array($source)
                || array_diff(array_keys($source), ['nodeId', 'revisionKind', 'revisionId']) !== []
                || !self::isUuid($source['nodeId'] ?? null)
                || !self::isUuid($source['revisionId'] ?? null)
                || !in_array($source['revisionKind'] ?? null, ['file', 'document'], true)
                || !is_string($item['sourceDigest'] ?? null)
                || preg_match('/\A[0-9a-f]{64}\z/', $item['sourceDigest']) !== 1
                || (array_key_exists('envelopeRef', $item) && !self::isUuid($item['envelopeRef']))
                || (array_key_exists('partyId', $item) && !self::isUuid($item['partyId']))) {
                throw new WireError('invalid_safe_access_input', 422, 'Invalid safe-access source binding.');
            }
            $seen[$checkRef] = true;
            $entry = [
                'checkRef' => $checkRef,
                'sourceRef' => [
                    'nodeId' => strtolower($source['nodeId']),
                    'revisionKind' => $source['revisionKind'],
                    'revisionId' => strtolower($source['revisionId']),
                ],
                'sourceDigest' => $item['sourceDigest'],
            ];
            if (array_key_exists('envelopeRef', $item)) {
                $entry['envelopeRef'] = strtolower($item['envelopeRef']);
            }
            if (array_key_exists('partyId', $item)) {
                $entry['partyId'] = strtolower($item['partyId']);
            }
            $normalized[] = $entry;
        }

        return [$input['action'], $normalized];
    }

    private static function isUuid(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i', $value) === 1;
    }
}
