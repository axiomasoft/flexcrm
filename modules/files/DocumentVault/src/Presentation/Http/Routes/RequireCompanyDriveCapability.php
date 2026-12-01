<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Presentation\Http\Routes;

use Closure;
use FlexCrm\Modules\DocumentVault\Infrastructure\Http\RequireFilesScope;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Vaulter\Drive\Repositories\DriveReadRepository;

final readonly class RequireCompanyDriveCapability
{
    public function __construct(private DriveReadRepository $drives, private RunFilesDriveOperation $transaction) {}

    public function handle(Request $request, Closure $next, string $capability): Response
    {
        [$scope, $actor] = RequireFilesScope::resolve($request);
        $allowed = $actor->can($capability);

        return $this->transaction->handle($request, function (Request $request) use ($scope, $allowed, $next): Response {
            $id = $request->route('drive');
            $drive = is_string($id) ? $this->drives->find($id) : null;
            if ($drive === null || $drive->tenant_id !== $scope->scopeId || ($drive->profile === 'company' && !$allowed)) {
                throw new NotFoundHttpException();
            }

            return $next($request);
        });
    }
}
