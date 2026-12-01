<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Presentation\Http\Routes;

use Closure;
use FlexCrm\Modules\DocumentVault\Infrastructure\Http\RequireFilesScope;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\OfficeFilesTransactionContext;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpFoundation\Response;

final readonly class RunFilesDriveOperation
{
    public function __construct(private DatabaseManager $database, private OfficeFilesTransactionContext $transaction) {}

    public function handle(Request $request, Closure $next, ?string $capability = null): Response
    {
        [$scope, $actor] = RequireFilesScope::resolve($request);
        if ($capability !== null && !$actor->can($capability)) {
            throw new AccessDeniedHttpException();
        }

        return $this->transaction->run($this->database->connection('pgsql'), $scope, fn (): Response => $next($request));
    }
}
