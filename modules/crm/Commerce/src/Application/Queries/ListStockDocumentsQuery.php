<?php
declare(strict_types=1);
namespace FlexCrm\Modules\Commerce\Application\Queries;
use FlexCrm\Modules\Commerce\Infrastructure\Repositories\PostStockDocumentRepository;
final readonly class ListStockDocumentsQuery { public function __construct(private PostStockDocumentRepository $repo) {} public function execute(array $store,array $filters=[]):array{return $this->repo->list($store,$filters);} }
