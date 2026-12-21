<?php
declare(strict_types=1);
namespace FlexCrm\Modules\Commerce\Application\Dtos;
final readonly class PostStockDocumentInput {
 public function __construct(public int $expectedVersion, public ?string $inventoryRevision=null, public bool $confirmVariance=false) {}
 public static function fromArray(array $input): self { return new self((int)($input['expectedVersion']??$input['expected_version']??0),$input['inventoryRevision']??null,(bool)($input['confirmVariance']??false)); }
}
