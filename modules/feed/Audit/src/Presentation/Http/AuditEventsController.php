<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Presentation\Http;

use DateTimeImmutable;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Audit\Application\Services\AuditMerkleVerifier;
use FlexCrm\Modules\Audit\Domain\ActiveAuditRole;
use FlexCrm\Modules\Audit\Application\Ports\AuditLogRepository;
use FlexCrm\Modules\Audit\Application\Ports\AuditSeals;
use FlexCrm\Modules\Audit\Domain\AuditCanonicalRow;
use FlexCrm\Modules\Audit\Domain\AuditCursor;
use FlexCrm\Modules\Audit\Domain\AuditRedactor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use UnexpectedValueException;

final readonly class AuditEventsController
{
    public function __construct(
        private AuditLogRepository $log,
        private AuditSeals $seals,
        private AuditMerkleVerifier $verifier,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $scope = $this->scope($request);
        $time = $request->query('created_at');
        $seq = $request->query('seq');
        abort_unless(($time === null && $seq === null) || (is_string($time) && is_string($seq)
            && preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}\.[0-9]{6}Z\z/', $time) === 1
            && self::validTime($time) && self::positiveSeq($seq)), 422);
        $limit = $this->limit($request, 200);
        $rows = $this->log->page($scope, $time, $seq, $limit + 1);
        $hasNext = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);
        $last = $hasNext ? $rows[count($rows) - 1] : null;

        return $this->response(['events' => array_map(AuditCanonicalRow::project(...), $rows),
            'next' => $last === null ? null : ['created_at' => $last['created_at'], 'seq' => $last['seq']]]);
    }

    public function proof(Request $request, string $id): JsonResponse
    {
        $scope = $this->scope($request);
        abort_unless(AuditRedactor::uuid($id), 404);
        $row = $this->log->event($scope, $id);
        abort_if($row === null, 404);
        $proof = $this->seals->proof($scope, $id, $row['created_at']);
        abort_if($proof === null, 404);
        try {
            $this->verifier->verify($row, $proof);
        } catch (UnexpectedValueException) {
            abort(503, 'Audit proof could not be verified.');
        }

        return $this->response(['event' => AuditCanonicalRow::project($row), 'proof' => $proof]);
    }

    public function export(Request $request): JsonResponse
    {
        $scope = $this->scope($request);
        try {
            $tx = $request->input('tx_id', '0');
            $seq = $request->input('seq', '0');
            $through = $request->input('snapshot_xmin');
            if (!is_string($tx) || !is_string($seq) || ($through !== null && !is_string($through))) {
                throw new InvalidArgumentException('Malformed export cursor.');
            }
            $cursor = new AuditCursor($tx, $seq);
            if ($through !== null) {
                new AuditCursor($through);
            }
        } catch (InvalidArgumentException) {
            abort(422, 'Invalid audit export cursor.');
        }
        $limit = $this->limit($request, 1000);
        $page = $this->log->export($scope, $cursor, $limit + 1, $through);
        $rows = $page['events'];
        $hasNext = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);
        $last = $hasNext ? AuditCursor::after($rows[count($rows) - 1]) : null;

        return $this->response([
            'events' => array_map(AuditCanonicalRow::project(...), $rows),
            'snapshot_xmin' => $page['snapshot_xmin'],
            'next' => $last === null ? null : ['tx_id' => $last->txId, 'seq' => $last->seq],
        ]);
    }

    private function scope(Request $request): ScopeContext
    {
        $role = $request->attributes->get(ActiveAuditRole::class);
        abort_unless($role instanceof ActiveAuditRole && $role->mayView(), 403);

        return $role->scope;
    }

    private function limit(Request $request, int $maximum): int
    {
        $limit = filter_var($request->input('limit', min(100, $maximum)), FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1, 'max_range' => $maximum]]);
        abort_if($limit === false, 422);

        return $limit;
    }

    private static function positiveSeq(string $seq): bool
    {
        try {
            return (new AuditCursor(seq: $seq))->seq !== '0';
        } catch (InvalidArgumentException) {
            return false;
        }
    }

    private static function validTime(string $time): bool
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s.u\Z', $time);

        return $date !== false && $date->format('Y-m-d\TH:i:s.u\Z') === $time;
    }

    private function response(array $body): JsonResponse
    {
        return response()->json($body, headers: ['Cache-Control' => 'private, no-store']);
    }
}
