# Edition: `box-crm`

Single-database PostgreSQL 19 `ModularBox` edition containing the 5 tenant cells (`crm`, `files`, `messenger`, `feed`, `ai`) and `BoxControlPlane` without `modules/central/*` or `axiomasoft/tenant-postgres`.

- Profile: `architecture/manifests/profiles.json` (`modular-box`)
- Compose: `docker/box/compose.yaml` (`pm.max_requests = 1`, `OCTANE_FORBIDDEN = true`)
- RLS: `ENABLE + FORCE` InitPlan RLS with locally signed Ed25519 `public.tenant_binding`
- CMS / Store: disabled (`s21_exceptions: []`)
