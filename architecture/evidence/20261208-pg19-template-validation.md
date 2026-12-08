# PostgreSQL 19 tenant template validation

The isolation boundary was a disposable, loopback-only PostgreSQL 19.0 cluster with pgvector 0.8.7, a separate Redis 7 instance and PHP 8.6.0. Central created the real template catalog with its host migrations. Each cell ran from the integration workspace with its Composer lock and pinned dependency sources. The tenant builder loaded zero vendor migration paths. Below, `evidence/validation/` denotes the local handoff directory alongside the integration worktree.

## Publication and clone

```bash
php apps/central/artisan flexcrm:template:build 35 --json
```

The regular Artisan command published v35 as READY. Its manifest SHA-256 was `de824c2bf22fc8b4deb5fddb8d729cff42ce31193216e4e2c6daae2526feadb5`. The catalog schema hash was `aaf191713df5d702c77f7cb1ae3fd3948515dd27c0652f27520589d7227645b7` and the signed physical digest was `4c6a47b7b81f96ece49eb5c604090f1a4b303ec1fe1bd3366d54fcb631211bec`. The sealed source had `datistemplate=true` and `datallowconn=false`. The builder attached 121 daily partitions each for integration events and deliveries, four monthly sales timeline partitions and four monthly audit partitions. An independent lifecycle probe confirmed idempotence and rejected a same-named relation with a wrong bound or parent.

The production `TenantDatabaseCloner` checked Ed25519, catalog hash, physical identity and the new account marker. CRM runtime could connect only after verification. The unseeded clone contains all 100 journal rows with exact source SHA-256 values and the expected executing roles. The complete journal export SHA-256 was `c0fd43bb3a8ec5285b043e22a9ac8b6ab5cc10108284892372d9e79a2bd82520`. Its custom dump SHA-256 is `26a489f64a5b8185a5b1c50e0cbc883b7dbf48afc3d91bd88f28998af215b04f`. `pg_restore --exit-on-error` reproduced the same journal export on a separate database with the default search path. The clone passed V1–V8 and 9,006 role/table checks with live TCP role connections. `TenantInitialSeeder` created one owner, one company, one membership, one root department and one signed entitlement snapshot. Unbound CRM runtime read zero rows and the repeated seed refused to overwrite the account.

Independent failure probes on v31 rejected an incorrect copied catalog hash before database creation and an untrusted signing key after creation while the runtime connection was still denied. Standard guarded compensation removed that failed clone. A normal lower-version build ran to the publication fence, returned failure and removed its staging and final database without changing the existing READY row or OID.

## Migration history and data

The copied original seq1–50 journal matched byte for byte after resume. A separate synthetic journal used exact historical file hashes for revised steps. The worker preserved those entries and rejected the wrong cell, login role and an unknown checksum. The synthetic rows establish replay behavior. Packman and DocumentVault probes started with the original physical relation shapes and applied the revised DDL in their own cell transactions. Packman kept the existing relation OID, registry row and facade. DocumentVault kept the relation OID, stored litigation hold and four trigger OIDs, and continued to deny a hard delete. Those probes did not record additional migrations.

The real seq94 upgrade covered existing correspondences in two companies. It preserved existing rows and accepted new same-company or NULL references. Cross-company references failed with `23503`, both definition deletions enforced NO ACTION, and deleting an instance cleared only the instance reference while preserving the company ID. Runtime and maintenance could not directly read or mutate the bridge keys. The checks also passed on a dump/restore copy. V4 rejected rollback-only probes that weakened vendor anchor policies, introduced stray tables, changed vendor inventory or owner, or granted outbox column or leaf privileges.

## Messenger and Wire

The live v35 Messenger service under `messenger_runtime` passed channel create and list, message send and repeat, poll creation, reaction add and repeat, read watermark and history. Rewriting the stored reaction emoji failed with `42501`. Independent entity and omnichannel probes passed send, repeat and history. Runtime created the entity channel. The omnichannel test started with a fixture channel. The worker pruned expired committed agent reply records in all three spaces while retaining active records, recent records and an old parent with a recent child. Runtime could not read installation metadata or invoke the pruner. The worker could not delete directly and received `22023` for invalid limits or spaces. Direct app SQL updates to protected status columns were rejected by the state guard.

On a separate seeded clone, exact original Git SQL installed the historical Audit function. DBA rebootstrap preserved its OID in Notifications, refreshed the body to reference physical relations, left a pinned invoker wrapper in Audit, retained runtime-only EXECUTE with owner `org_tree_reader`, and left every journal row unchanged. A second bootstrap reproduced the same catalog. A changed historical body failed with `55000` and rolled back. The Audit alias required existing schema usage, supplied temporarily on the historical fixture.

The v35 Notifications repository admitted a seeded company member, department member and active group member using the standard bound runtime transaction. It rejected a departed group member, unknown type, missing company, wrong actor and unbound runtime. Direct runtime reads of org users or group memberships, invoking Audit without namespace permission, and the unrelated CRM runtime invoking the canonical function failed with `42501`. The DBA refresh added the needed physical column access for the NOLOGIN function owner. It left email, phone and department member role inaccessible to that role.

Independent live CRM–Central HTTP on Entitlements commit `8c3db3ecddce2fd4b0f90966bcd3f235ad666e75` verified the Ed25519 response to a signed GET. The valid read returned revision 7 with 200. An identical request returned signed 409 `replay_detected` and a fresh request with minimum revision 8 returned signed 503 `entitlement_snapshot_stale`.

## Qualification boundary

The Messenger erasure handler probe reached the canonical table and failed with `42703` for `msg_erasure_executions.redacted_count` before reaching Chatom cleanup. A later Central Billing migration was outside the template catalog fixture and failed while resolving `billium_event_contract`. The local isolation receipts do not substitute for the release gate's signed live evidence and approved N−1 archive. Raw build, clone, seed, role, compatibility, partition and Wire receipts are in the handoff directory.
