# FlexCRM agent context

- apps/ holds central, crm, files, messenger, feed and ai.
- modules/ owns product logic. Messenger owns modules/messenger/ and modules/notifications/. Feed owns modules/feed/ and modules/audit/. modules/verticals/ belongs to crm.
- packages/ holds neutral chassis. contracts/ and architecture/manifests/ define boundaries.
- FlexCRM uses [Axioma Soft packages](README.md#пакеты-axioma-soft). Locate the owning repository in ~/projects/packages/ first, cloning it there if absent. Make reusable changes in that checkout, test, commit and push them upstream. Verify the published SHA and sync the workstation checkout before pinning it in FlexCRM. Keep product-specific adapters here. Never commit vendor copies or generated package archives.
- Run tools/bin/ctx locate <symbol|route|table|module> and tools/bin/ctx slice <Module> --compact.
- Read the task card §1 for targeted sources, and edit only its §2 write set.
- Each executor must personally clean up its task-owned temporary resources before finishing or returning a handoff, including failed runs. Follow `plan/EXECUTION.md`: save evidence and committed work or patches, then tear down temporary Docker resources, generated copies and completed worktrees. Report cleanup, disk usage and explicitly handed-off resources. Cleanup confirmation is required to close the task. Preserve active, shared, and other-project resources.
- Run FLEXCRM_PROFILE=m1-mvp tools/bin/gate --mode=full --receipt-out=/tmp/gate.json when acceptance infrastructure is available.

S00 Lock task scope and require nonempty evidence.
S01 Wire uses nonblocking transactional locks and replay fences.
S02 Canonicalize signed JSON with RFC 8785 and reject duplicate keys.
S03 Enforce monotonic deadlines and consume NoDiscard returns.
S04 Keep external I/O outside database transactions.
S05 Persist intent before remote effects and reconcile by operation ID.
S06 Fence outbox workers and retain uncertain outcomes.
S07 Require PG 19, fixed roles and pinned definer search paths.
S08 Verify tenant binding, set local GUCs and enforce InitPlan RLS.
S09 Fence partition detach and ban session advisory locks.
S10 Run immutable least-privilege containers.
S11 Fail closed on identity proof and project boundary fields recursively.
S12 Hold encrypted data until custody and PITR checks permit purge.
S13 Run all 12 gate steps and compare against approved N−1 contracts.
S14 Require nine AST collectors and fresh, complete per-cell facts.
S15 Resolve ownership from manifests and bound context output.
S16 Verify OCI attestations and cryptographically bind live evidence.
S17 Keep chassis neutral and scope predicates parameterized.
S18 Record benchmarks and reject skipped qualification.
S21 Load zero vendor migrations.

If .codegraph/ exists, use codegraph_explore or codegraph explore before grep or source reads.
