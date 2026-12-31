# Edition: `box-crm-cms`

Single-database PostgreSQL 19 `ModularBox` edition combining the 5 tenant cells with FlexCMS public site publishing via `BridgeSitesFlexCms` (`PublicSitePublisherPort`).

- Profile: `architecture/manifests/profiles.json` (`modular-box`)
- CMS Roles: `cms_owner`, `cms_migrator`, `cms_runtime` (`search_path=public`)
- S21 Exception: `box-cms-public-migrations` (scoped exclusively to `modular-box` in `architecture/manifests/version-exceptions.json`)
- Zero `modules/central/*`, zero `axiomasoft/tenant-postgres`
