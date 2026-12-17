<?php

declare(strict_types=1);

namespace App\Operations;

use FlexChassis\Kernel\Scope\ScopeContext;

/**
 * Registered by the owning module. No handler or kind comes from the HTTP body.
 *
 * @phpstan-type Command array{operation_id:string,subject_id:string,actor_id:string,input_digest:string,payload:array}
 * @phpstan-type Outcome array{state:'succeeded'|'failed'|'cancelled'|'uncertain',result_ref?:string,receipt_digest?:string,error_code?:string,retry_delay_seconds?:int,retry_after_seconds?:int}
 */
interface CrmOperationIntentHandler
{
    public function kind(): string;

    /** Count every issued reconciliation lease, even if the worker dies. */
    public function maxReconciliationAttempts(): int;

    /** Local subject, actor and current grant checks. Throw on denial. */
    public function authorize(ScopeContext $scope, string $actorId, string $subjectId, string $action): void;

    /** Read by original operation_id. Only authoritative absence may return null.
     * @param Command $command
     * @return Outcome|null
     */
    public function reconcile(array $command, int $deadlineNs): ?array;

    /** Submit under the original operation_id, respecting the monotonic deadline.
     * @param Command $command
     * @return Outcome
     */
    public function submit(array $command, int $deadlineNs): array;

    /** Project verified evidence and outbox events locally after CAS, in the same commit.
     * @param Command $command
     * @param Outcome $outcome
     */
    public function project(array $command, array $outcome): void;
}
