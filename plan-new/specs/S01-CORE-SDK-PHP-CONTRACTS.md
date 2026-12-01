# S01. Контракты Core SDK (`packages/sdk`) и Рантайма Операций — Маршрутный индекс

> **Для экономии контекста агентов-исполнителей спецификация S01 разбита на 2 целевых файла в [`specs/sdk/`](./sdk/README.md).** Исполнитель задачи открывает **только** нужный срез ниже.

| Срез | Файл | Размер | Когда читать |
|---|---|---:|---|
| **S01.1** | [`sdk/01-sdk-tree-and-manifests.md`](./sdk/01-sdk-tree-and-manifests.md) | ~4 KB | Дерево `packages/sdk`, `ModuleManifest`, `VerticalModuleContract`, `FederatedModuleContract`, атрибуты операций (`E2.1`, `E2.2`, `E9.1`, `E9.4`) |
| **S01.2** | [`sdk/02-ring0-runtime-and-entity-authority.md`](./sdk/02-ring0-runtime-and-entity-authority.md) | ~13 KB | Контракты Кольца 0 (`DomainProblem`, `OperationPipeline`, `ManifestCompiler`, `ProblemProjector`) и Wire RPC `EntityAuthority` (`E1.1`, `E2.3`, `E2.4`, `E5.2`) |
