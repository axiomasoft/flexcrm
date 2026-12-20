<?php
declare(strict_types=1);
namespace FlexCrm\Modules\Commerce\Application\Actions;
use FlexCrm\Modules\Commerce\Infrastructure\Repositories\PostStockDocumentRepository;
final readonly class CancelStockDocumentAction { public function __construct(private PostStockDocumentRepository $repo) {} public function execute(string $id,array $input):array{return $this->repo->cancel($id,(int)($input['expectedVersion']??0));} }
