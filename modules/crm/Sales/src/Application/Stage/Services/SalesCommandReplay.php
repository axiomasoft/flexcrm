<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Stage\Services;

use Closure;
use FlexCrm\Modules\Sales\Application\Request\Ports\ConversionRepository;
use FlexCrm\Modules\Sales\Contracts\IdempotencyRepository;

final readonly class SalesCommandReplay
{
    public function __construct(private ConversionRepository $locks, private IdempotencyRepository $idempotency) {}

    /**
     * @template T of array<string, mixed>
     * @param array{key: string, hash: string}|null $command
     * @param Closure(): T $write
     * @return T
     */
    public function execute(string $company, string $scope, ?array $command, Closure $write): array
    {
        if ($command === null) {
            return $write();
        }

        $this->locks->acquireLock('crm_idempotency', $company.':'.$scope.':'.$command['key']);
        $replay = $this->idempotency->begin($company, $scope, $command['key'], $command['hash']);
        if ($replay !== null) {
            /** @var T */
            return $replay['payload'];
        }

        $receipt = $write();
        $this->idempotency->complete($company, $scope, $command['key'], 200, $receipt);

        return $receipt;
    }
}
