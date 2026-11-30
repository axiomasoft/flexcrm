<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AccessControl\Infrastructure\Wire;

use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

final class AccessWireAdmissionFailure extends RuntimeException
{
    public function __construct(private readonly Response $response)
    {
        parent::__construct('Access Wire admission failed.', $response->getStatusCode());
    }

    public function render(): Response
    {
        return $this->response;
    }
}
