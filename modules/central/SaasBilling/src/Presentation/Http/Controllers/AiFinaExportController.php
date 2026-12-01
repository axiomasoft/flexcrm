<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SaasBilling\Presentation\Http\Controllers;

use DomainException;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexCrm\Modules\SaasBilling\Application\AckAiFinaCursorHandler;
use FlexCrm\Modules\SaasBilling\Application\ExportAiFinaFactsHandler;
use FlexCrm\Modules\SaasBilling\Application\RunAccount62ReconciliationHandler;
use FlexCrm\Modules\SaasBilling\Domain\BillingScope;
use FlexCrm\Modules\SaasBilling\Infrastructure\Accounting\AiFinaExportCursorRepository;
use FlexCrm\Modules\SaasBilling\Infrastructure\Accounting\AiFinaReconciliationRepository;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use InvalidArgumentException;
use JsonException;

final readonly class AiFinaExportController
{
    /** Set by the host's authenticated AiFina service guard after seller authorization. */
    public const VERIFIED_SCOPE_ATTRIBUTE = 'aifina.verified_billing_scope';

    public function __construct(
        private AiFinaExportCursorRepository $export,
        private AiFinaReconciliationRepository $runs,
        private JcsCanonicalizer $jcs,
    ) {}

    public static function registerRoutes(Router $router, string $serviceGuard): void
    {
        $router->get('/api/v1/aifina/facts', [self::class, 'facts'])->middleware($serviceGuard);
        $router->post('/api/v1/aifina/cursors/ack', [self::class, 'acknowledge'])->middleware($serviceGuard);
        $router->get('/api/v1/aifina/reconciliation/account-62', [self::class, 'reconciliation'])->middleware($serviceGuard);
    }

    public function facts(Request $request): JsonResponse
    {
        return $this->respond($request, $request->query('seller_ref'), function (BillingScope $scope) use ($request): array {
            $after = $request->query('after_seq');
            $limit = $this->sequence($request->query('limit', '100'));

            return (new ExportAiFinaFactsHandler($this->export))->execute(
                $scope, $after === null ? null : $this->sequence($after), $limit,
            );
        });
    }

    public function acknowledge(Request $request): JsonResponse
    {
        if (!$request->attributes->get(self::VERIFIED_SCOPE_ATTRIBUTE) instanceof BillingScope) {
            return $this->problem(401, 'AiFina service authentication required');
        }
        if (!$request->isJson()) {
            return $this->problem(422, 'Expected a JSON acknowledgement');
        }
        try {
            $input = json_decode($this->jcs->canonicalize($request->getContent(), zeroFloat: true), flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return $this->problem(422, 'Invalid acknowledgement JSON');
        }
        if (!$input instanceof \stdClass || count(get_object_vars($input)) !== 2
            || !isset($input->seller_ref, $input->seq)) {
            return $this->problem(422, 'Expected seller_ref and seq');
        }

        return $this->respond($request, $input->seller_ref, fn (BillingScope $scope): array => [
            'last_acked_seq' => (new AckAiFinaCursorHandler($this->export))->execute(
                $scope, $this->sequence($input->seq),
            ),
        ]);
    }

    public function reconciliation(Request $request): JsonResponse
    {
        return $this->respond($request, $request->query('seller_ref'), function (BillingScope $scope) use ($request): ?array {
            $start = $request->query('period_start');
            $end = $request->query('period_end');
            if (!is_string($start) || !is_string($end)) {
                throw new InvalidArgumentException('A reconciliation period is required.');
            }
            RunAccount62ReconciliationHandler::assertPeriod($start, $end);

            return $this->runs->latest($scope, $start, $end);
        });
    }

    private function respond(Request $request, mixed $seller, callable $operation): JsonResponse
    {
        $scope = $request->attributes->get(self::VERIFIED_SCOPE_ATTRIBUTE);
        if (!$scope instanceof BillingScope) {
            return $this->problem(401, 'AiFina service authentication required');
        }
        if (!is_string($seller) || $seller === '') {
            return $this->problem(422, 'Seller reference required');
        }
        if ($scope->sellerRef !== $seller) {
            return $this->problem(403, 'Seller is outside the authenticated scope');
        }
        try {
            $result = $operation($scope);
        } catch (InvalidArgumentException $e) {
            return $this->problem(422, $e->getMessage());
        } catch (DomainException $e) {
            return $this->problem(409, $e->getMessage());
        } catch (QueryException $e) {
            if ($e->getCode() !== '55P03') {
                throw $e;
            }

            return $this->problem(409, 'AiFina cursor is busy');
        }

        return $result === null ? $this->problem(404, 'Reconciliation run not found')
            : response()->json($result)->header('Cache-Control', 'no-store');
    }

    private function sequence(mixed $value): int
    {
        if (is_int($value)) {
            $value = (string) $value;
        }
        if (!is_string($value) || !preg_match('/\A(?:0|[1-9][0-9]{0,18})\z/', $value)
            || (string) (int) $value !== $value) {
            throw new InvalidArgumentException('Expected an unsigned bigint cursor.');
        }

        return (int) $value;
    }

    private function problem(int $status, string $title): JsonResponse
    {
        return response()->json(['type' => 'about:blank', 'title' => $title, 'status' => $status], $status)
            ->header('Content-Type', 'application/problem+json')
            ->header('Cache-Control', 'no-store');
    }
}
