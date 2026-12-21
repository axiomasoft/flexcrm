<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Infrastructure\Wire;

use FlexChassis\Wire\{WireOperation, WireOutcome};
use FlexCrm\Modules\Feed\Domain\FeedAccess;
use Ramsey\Uuid\Uuid;
use RuntimeException;

/**
 * Read-only Wire client for Files /internal/v1/files/nodes/resolve-pointer.
 * Reuses F3.4 pointer resolution with purpose = 'feed_post_subject'.
 */
final readonly class ResolveFilesPointerClient
{
    public const string OPERATION = 'files.nodes.resolve_pointer_wire';
    public const string PATH = '/internal/v1/files/nodes/resolve-pointer';
    public const string PURPOSE = 'feed_post_subject';

    public function __construct(private FeedWireClient $wire) {}

    /**
     * @return array{allowed:bool,node_id:string,revision_id:?string,route:?string}
     */
    public function resolve(FeedAccess $access, string $nodeId, ?string $revisionId = null): array
    {
        $op = new WireOperation(self::OPERATION, 'POST', self::PATH, mutation: false);
        $body = [
            'nodeId' => $nodeId,
            'mode' => $revisionId !== null ? 'pin' : 'latest',
            'purpose' => self::PURPOSE,
        ];
        if ($revisionId !== null) {
            $body['revisionId'] = $revisionId;
        }

        try {
            $result = $this->wire->call($access, 'files', $op, Uuid::uuid7()->toString(), null, $body);
            if ($result->outcome !== WireOutcome::Applied || !is_object($result->data)) {
                return ['allowed' => false, 'node_id' => $nodeId, 'revision_id' => null, 'route' => null];
            }

            return [
                'allowed' => true,
                'node_id' => (string) ($result->data->nodeId ?? $nodeId),
                'revision_id' => isset($result->data->revisionId) ? (string) $result->data->revisionId : null,
                'route' => '/work/files/nodes/'.($result->data->nodeId ?? $nodeId),
            ];
        } catch (RuntimeException | \InvalidArgumentException) {
            return ['allowed' => false, 'node_id' => $nodeId, 'revision_id' => null, 'route' => null];
        }
    }
}
