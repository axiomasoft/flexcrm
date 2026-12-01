<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Presentation\Http\Routes;

use Closure;
use FlexCrm\Modules\DocumentVault\Infrastructure\Http\RequireFilesScope;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\OfficeFilesTransactionContext;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\Request;
use LogicException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

final readonly class RequireIdleFilesRequest
{
    public function __construct(private DatabaseManager $database) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ($this->database->connection('pgsql')->transactionLevel() !== 0) {
            throw new ServiceUnavailableHttpException(null, 'Files request admission requires an idle connection.');
        }
        [$scope] = RequireFilesScope::resolve($request);
        try {
            OfficeFilesTransactionContext::forCompany($scope);
        } catch (LogicException) {
            throw new AccessDeniedHttpException();
        }

        return $next($request);
    }
}
