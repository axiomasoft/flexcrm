# Edition: `box-crm-cms-store`

Single-database PostgreSQL 19 `ModularBox` edition combining CRM, FlexCMS site publishing (`BridgeSitesFlexCms`), and Commerce/Store (`axiomasoft/commerz*` + `flexstore/cms-bridge`).

- Profile: `architecture/manifests/profiles.json` (`modular-box`)
- CMS Roles: `cms_owner`, `cms_migrator`, `cms_runtime` (`search_path=public`)
- S21 Exception: `box-cms-public-migrations` (scoped exclusively to `modular-box` in `architecture/manifests/version-exceptions.json`)
- Zero `modules/central/*`, zero `axiomasoft/tenant-postgres`
