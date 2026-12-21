<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Presentation\Http\Controllers;

use FlexCrm\Modules\Commerce\Infrastructure\CommercePersistenceErrorMapper;
use Closure;
use FlexChassis\Kernel\Entitlements\RequiresEntitlement;
use FlexCrm\Modules\Access\Contracts\AccessPipeline;
use FlexCrm\Modules\Access\Contracts\FieldPolicyEnforcer;
use FlexCrm\Modules\Access\Contracts\PreparedAuthorization;
use FlexCrm\Modules\Commerce\Application\Actions\ChangeOrderAction;
use FlexCrm\Modules\Commerce\Application\Actions\{SaveStockDocumentAction,PostStockDocumentAction,ReceiveStockDocumentAction,CancelStockDocumentAction,ReverseStockDocumentAction};
use FlexCrm\Modules\Commerce\Application\Queries\{ListStockDocumentsQuery,ReadStockDocumentQuery,ReadInventoryOperationQuery};
use FlexCrm\Modules\Commerce\Application\Actions\ConvertQuoteToOrderHandler;
use FlexCrm\Modules\Commerce\Application\Actions\ManageCatalogHandler;
use FlexCrm\Modules\Commerce\Application\Actions\PrepareDealQuoteAction;
use FlexCrm\Modules\Commerce\Application\Dtos\PrepareDealQuoteInput;
use FlexCrm\Modules\Commerce\Application\Services\B2bQuoteWorkflowHandler;
use FlexCrm\Modules\Commerce\Domain\StoreScopeGuard;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Commerce\Domain\Problems\CommerceProblems;
use FlexCrm\Modules\Commerce\Presentation\Http\Requests\CommerceRequest;
use FlexCrm\Modules\Commerce\Presentation\Http\Resources\CommerceResource;
use Symfony\Component\HttpFoundation\Response;

#[RequiresEntitlement('commerce.enabled', self::SLOT)]
final readonly class CommerceController
{
    public const string SLOT = 'app:tenant_commerce';

    public function __construct(
        private AccessPipeline $access,
        private FieldPolicyEnforcer $fields,
        private StoreScopeGuard $scope,
        private ManageCatalogHandler $catalog,
        private B2bQuoteWorkflowHandler $quotes,
        private ConvertQuoteToOrderHandler $convert,
        private ChangeOrderAction $changeOrder,
        private SaveStockDocumentAction $stockDocuments,
        private PostStockDocumentAction $postStock,
        private ReceiveStockDocumentAction $receiveStock,
        private CancelStockDocumentAction $cancelStock,
        private ReverseStockDocumentAction $reverseStock,
        private ListStockDocumentsQuery $listStock,
        private ReadStockDocumentQuery $readStock,
        private ReadInventoryOperationQuery $readInventoryOperation,
        private PrepareDealQuoteAction $prepareQuote,
    ) {}

    #[RequiresEntitlement('commerce.catalog.enabled', self::SLOT)]
    public function products(CommerceRequest $request, ?string $id = null): Response
    {
        return $this->catalog($request, 'products', 'commerce.catalog.manage',
            'commerce.catalog.enabled', $id);
    }

    #[RequiresEntitlement('commerce.catalog.enabled', self::SLOT)]
    public function prices(CommerceRequest $request, ?string $id = null): Response
    {
        return $this->catalog($request, 'price-lists', 'commerce.price.manage', 'commerce.catalog.enabled', $id);
    }

    #[RequiresEntitlement('commerce.b2b_quotes.enabled', self::SLOT)]
    public function quotes(CommerceRequest $request, ?string $id = null): Response
    {
        $operation = $request->route('operation') ?? match ($request->method()) {
            'POST' => 'request', 'PATCH' => 'update', 'DELETE' => 'cancel', default => $id === null ? 'list' : 'show',
        };
        $permission = 'commerce.quote.'.match ($operation) {
            'list', 'show' => 'view', 'request' => 'create', 'approve', 'convert' => $operation, default => 'edit',
        };
        $ifMatch = $request->header('If-Match');
        $idempotencyKey = $request->header('Idempotency-Key');
        $work = fn (array $store, array $input): array => match ($operation) {
            'convert' => $this->convert->execute($store, strtolower((string) $id), is_string($ifMatch) ? $ifMatch : null),
            'request' => $this->prepareQuote->execute($store, PrepareDealQuoteInput::fromArray($input, is_string($idempotencyKey) ? $idempotencyKey : null)),
            default => $this->quotes->execute($store, $operation, $id === null ? null : strtolower($id), $input, is_string($ifMatch) ? $ifMatch : null),
        };

        $response = $this->execute($request, 'quotes', $operation, $permission, 'commerce.b2b_quotes.enabled', $work,
            in_array($operation, ['request', 'convert'], true) ? 'crm.deal.edit' : null);
        if ($operation !== 'list' && $response->getStatusCode() < 300) {
            $payload = json_decode((string) $response->getContent(), true);
            $etagId = $payload['data']['revision_token'] ?? $payload['data']['id'] ?? null;
            if (is_string($etagId) && $etagId !== '') {
                $response->headers->set('ETag', '"'.$etagId.'"');
            }
        }

        return $response;
    }

    public function orders(CommerceRequest $request, ?string $id = null): Response
    {
        if ($request->isMethodSafe()) {
            return $this->catalog($request, 'orders', 'commerce.order.view', 'commerce.enabled', $id);
        }
        $operation = $request->isMethod('DELETE') ? 'cancel' : 'change';

        return $this->execute($request, 'orders', $operation, 'commerce.order.edit', 'commerce.enabled',
            fn (array $store, array $input): array => $this->changeOrder->execute($store, $operation, strtolower($id), $input));
    }

    #[RequiresEntitlement('commerce.b2b_quotes.enabled', self::SLOT)]
    public function createOrder(CommerceRequest $request): Response
    {
        return $this->execute($request, 'orders', 'create', 'commerce.quote.convert', 'commerce.b2b_quotes.enabled',
            fn (array $store, array $input): array => $this->convert->execute($store, strtolower($input['quote_id'])),
            'crm.deal.edit', 'commerce.order.create');
    }

    #[RequiresEntitlement('commerce.inventory.enabled', self::SLOT)]
    public function inventory(CommerceRequest $request, ?string $id = null): Response
    {
        $operation = (string) ($request->route('operation') ?? match ($request->method()) { 'POST' => 'create', 'PATCH' => 'update', default => $id === null ? 'list' : 'show' });
        $work = function (array $store, array $input) use ($operation, $id, $request): array {
            return match ($operation) {
                'create' => $this->stockDocuments->execute($store, 'create', null, $input),
                'update' => $this->stockDocuments->execute($store, 'update', $id, $input),
                'show' => $this->readStock->execute((string) $id),
                'list' => $this->listStock->execute($store, $input),
                'post' => $this->postStock->execute((string) $id, $input, (string) $request->header('Idempotency-Key', '')),
                'receive' => $this->receiveStock->execute((string) $id, $input, (string) $request->header('Idempotency-Key', '')),
                'cancel' => $this->cancelStock->execute((string) $id, $input),
                'reverse' => $this->reverseStock->execute((string) $id, $input, (string) $request->header('Idempotency-Key', '')),
                'operation_status' => $this->readInventoryOperation->execute((string) $id) ?? throw CommerceProblems::missing(),
                default => throw CommerceProblems::invalid(),
            };
        };
        return $this->execute($request, 'inventory', $operation, 'commerce.stock.manage', 'commerce.inventory.enabled', $work);
    }

    #[RequiresEntitlement('commerce.shipping.enabled', self::SLOT)]
    public function shipping(CommerceRequest $request): Response
    {
        return $this->catalog($request, 'shipping', 'commerce.catalog.manage', 'commerce.shipping.enabled');
    }

    #[RequiresEntitlement('commerce.promotions.enabled', self::SLOT)]
    public function promotions(CommerceRequest $request): Response
    {
        return $this->catalog($request, 'promotions', 'commerce.promotion.manage', 'commerce.promotions.enabled');
    }

    #[RequiresEntitlement('commerce.subscriptions.enabled', self::SLOT)]
    public function subscriptions(CommerceRequest $request): Response
    {
        return $this->catalog($request, 'subscriptions', 'commerce.order.view', 'commerce.subscriptions.enabled');
    }

    #[RequiresEntitlement('commerce.storefront.enabled', self::SLOT)]
    public function storefront(CommerceRequest $request): Response
    {
        return $this->catalog($request, 'storefront', 'commerce.catalog.manage', 'commerce.storefront.enabled');
    }

    private function catalog(CommerceRequest $request, string $kind, string $permission, string $feature, ?string $id = null): Response
    {
        $operation = match ($request->method()) {
            'POST' => 'create', 'PATCH' => 'update', 'DELETE' => 'delete', default => $id === null ? 'list' : 'show',
        };

        return $this->execute($request, $kind, $operation, $permission, $feature,
            fn (array $store, array $input): array => $this->catalog->execute($store, $kind, $operation, $id === null ? null : strtolower($id), $input));
    }

    private function execute(
        CommerceRequest $request,
        string $kind,
        string $operation,
        string $permission,
        string $feature,
        Closure $work,
        ?string ...$additionalPermissions,
    ): Response {
        $input = $request->dataFor($kind, $operation);
        $selectors = $request->validated();
        $write = !$request->isMethodSafe();
        $grant = $this->access->prepare($permission, array_unique([...CommerceResource::FIELDS, ...self::inputPaths($input)]),
            $feature, input: $write ? $input : null);
        self::assertCompanyGrant($grant);
        foreach (array_filter($additionalPermissions) as $additionalPermission) {
            $secondary = $this->access->prepare($additionalPermission, [], $feature, input: []);
            self::assertCompanyGrant($secondary);
            if ($secondary->accountId !== $grant->accountId || $secondary->companyId !== $grant->companyId
                || $secondary->actorId !== $grant->actorId || $secondary->activeRoleId !== $grant->activeRoleId
                || $secondary->assignmentId !== $grant->assignmentId || $secondary->sessionEpoch !== $grant->sessionEpoch
                || $secondary->roleRevision !== $grant->roleRevision || $secondary->accessEpoch !== $grant->accessEpoch
                || $secondary->policyEpoch !== $grant->policyEpoch || $secondary->orgScopeEpoch !== $grant->orgScopeEpoch
                || $secondary->hierarchyEpoch !== $grant->hierarchyEpoch) {
                throw CommerceProblems::fromCode('authorization_changed', 409);
            }
        }
        $result = $this->access->execute($grant, fn (): array => $work(
            $this->scope->requireStore($grant->companyId, strtolower($selectors['store_id']), strtolower($selectors['channel_id'])),
            $input,
        ));
        if ($request->isMethod('DELETE')) {
            return new Response(status: 204);
        }
        $project = fn (array $record): array => $this->fields->projectRead($grant->fields, CommerceResource::project($record));
        if ($operation === 'list') {
            return CommerceResource::collection(array_map($project, $result))->response();
        }

        return (new CommerceResource($project($result)))->response()->setStatusCode(
            in_array($operation, ['request', 'create', 'stage', 'renegotiate', 'approve', 'convert'], true) ? 201 : 200,
        );
    }

    private static function assertCompanyGrant(PreparedAuthorization $grant): void
    {
        if (!in_array($grant->dataScope, ['company', 'holding_subtree', 'holding_all'], true)
            || !in_array($grant->companyId, $grant->companyScopeIds, true)) {
            throw CommerceProblems::denied();
        }
    }

    /** @return list<string> */
    private static function inputPaths(array $input, string $parent = ''): array
    {
        $paths = [];
        foreach ($input as $key => $value) {
            $path = is_int($key) ? $parent : ($parent === '' ? $key : $parent.'.'.$key);
            $paths[] = $path;
            if (is_array($value)) {
                array_push($paths, ...self::inputPaths($value, $path));
            }
        }

        return array_unique($paths);
    }
}
