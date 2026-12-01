<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Domain;

use InvalidArgumentException;

final class AuditRedactor
{
    public const array CHANGE = ['changed' => true, 'redacted' => 'pii_v1'];

    public static function uuid(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z/', $value) === 1;
    }

    /** @return array<string, mixed> */
    public function redact(array $input, ?string $companyId, string $operationId, array $actor, ?string $traceparent): array
    {
        $action = $input['action'] ?? null;
        $type = $input['entity_type'] ?? null;
        $id = $input['entity_id'] ?? null;
        if (!is_string($action) || !preg_match('/\A[a-z][a-z0-9_]*(?:[.][a-z][a-z0-9_]*){1,5}\z/', $action)
            || strlen($action) > 128 || !is_string($type) || !preg_match('/\A[a-z][a-z_]{0,47}\z/', $type)
            || !self::uuid($id) || !self::uuid($operationId) || ($companyId !== null && !self::uuid($companyId))) {
            throw new InvalidArgumentException('Audit requires a named action and opaque identifiers.');
        }
        $kind = $actor['type'] ?? null;
        if (!in_array($kind, ['human', 'user', 'ai_agent', 'service', 'system', 'anonymous'], true)) {
            throw new InvalidArgumentException('Unknown audit actor type.');
        }
        $result = ['type' => $kind];
        if (!in_array($kind, ['system', 'anonymous'], true)) {
            foreach (['id', 'active_role_id'] as $field) {
                if (self::uuid($actor[$field] ?? null)) {
                    $result[$field] = $actor[$field];
                }
            }
        }
        if ($kind !== 'anonymous') {
            foreach (['ip_hash', 'user_agent_hash'] as $field) {
                if (is_string($actor[$field] ?? null) && preg_match('/\A[a-zA-Z0-9_-]{1,64}:[a-f0-9]{64}\z/', $actor[$field])) {
                    $result[$field] = $actor[$field];
                }
            }
        }

        return [
            'company_id' => $companyId,
            'actor_json' => $result,
            'action' => $action,
            'entity_type' => $type,
            'entity_id' => $id,
            'before_diff' => ($input['before_diff'] ?? null) === null ? null : self::CHANGE,
            'after_diff' => ($input['after_diff'] ?? null) === null ? null : self::CHANGE,
            'operation_id' => $operationId,
            'traceparent' => $kind !== 'anonymous' && $traceparent !== null
                && preg_match('/\A00-[a-f0-9]{32}-[a-f0-9]{16}-[a-f0-9]{2}\z/', $traceparent) === 1 ? $traceparent : null,
            'redaction_version' => 1,
            'pii_diff_ciphertext' => null,
            'pii_subject_key_id' => null,
        ];
    }
}
