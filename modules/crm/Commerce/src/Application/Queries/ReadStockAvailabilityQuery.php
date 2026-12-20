<?php
declare(strict_types=1);
namespace FlexCrm\Modules\Commerce\Application\Queries;
use FlexCrm\Modules\Commerce\Domain\Contracts\CommerzStockGateway;
final readonly class ReadStockAvailabilityQuery { public function __construct(private CommerzStockGateway $stock) {} public function execute(string $company,string $item,?string $warehouse=null):array{return $this->stock->checkAvailability($company,$item,$warehouse);} }
