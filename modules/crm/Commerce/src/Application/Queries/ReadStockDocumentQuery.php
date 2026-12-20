<?php
declare(strict_types=1);
namespace FlexCrm\Modules\Commerce\Application\Queries;
use FlexCrm\Modules\Commerce\Infrastructure\Repositories\PostStockDocumentRepository;
final readonly class ReadStockDocumentQuery { public function __construct(private PostStockDocumentRepository $repo) {} public function execute(string $id):array{return $this->repo->find($id);} }
