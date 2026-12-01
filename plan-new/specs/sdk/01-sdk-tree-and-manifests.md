# S01.1 — Дерево файлов и манифесты `packages/sdk` (`axiomasoft/flex-sdk`)

> **Модульный срез спецификации:** [`../S01-CORE-SDK-PHP-CONTRACTS.md`](../S01-CORE-SDK-PHP-CONTRACTS.md) · **Верховная конституция:** [`../../DECISIONS.md`](../../DECISIONS.md)
> *Файл выделен для точечного чтения агентом-исполнителем без загрузки монолитной спецификации.*

---

## 1. Полное дерево файлов `packages/sdk` (`axiomasoft/flex-sdk`)

```text
packages/sdk/
├── composer.json                                        # эталон: plan-new/examples/sdk/composer.json
├── src/
│   ├── ModuleManifest.php                               # эталон: plan-new/examples/sdk/ModuleManifest.php
│   ├── VerticalModuleContract.php                       # эталон: plan-new/examples/sdk/VerticalModuleContract.php
│   ├── FederatedModuleContract.php                      # эталон: plan-new/examples/sdk/FederatedModuleContract.php
│   ├── Attributes/
│   │   ├── HttpMethod.php
│   │   ├── IdempotencyPolicy.php
│   │   ├── HitlPolicy.php
│   │   ├── Operation.php
│   │   ├── ExposeRest.php
│   │   ├── ExposeWire.php
│   │   ├── ExposeMcp.php
│   │   ├── RequiresEntitlement.php
│   │   ├── RequiresPermission.php
│   │   ├── FromRoute.php
│   │   └── FromQuery.php
│   ├── Operations/
│   │   ├── OperationContext.php                         # эталон: plan-new/examples/sdk/Operations/OperationContext.php
│   │   ├── OperationDescriptor.php
│   │   └── JsonSchemaValueObject.php
│   ├── Entity/
│   │   ├── EntityTypeKey.php                            # эталон: plan-new/examples/sdk/Entity/EntityContracts.php
│   │   ├── EntityRef.php
│   │   ├── DiscussionProfile.php
│   │   ├── DriveProfile.php
│   │   ├── RetentionProfile.php
│   │   ├── EntityTypeDescriptor.php
│   │   ├── EntityTypeContributor.php
│   │   ├── EntityAccessRequestItem.php
│   │   ├── EntityAccessDecision.php
│   │   └── EntitySummaryItem.php
│   ├── Access/
│   │   ├── FieldAccessMode.php                          # эталон: plan-new/examples/sdk/Access/AccessContracts.php
│   │   ├── PermissionDefinition.php
│   │   ├── RolePresetGrant.php
│   │   └── PermissionCatalogContributor.php
│   ├── Settings/
│   │   ├── SettingsScopeLevel.php                       # эталон: plan-new/examples/sdk/Settings/SettingsContracts.php
│   │   ├── SettingDefinition.php
│   │   ├── SettingOverrideLayer.php
│   │   ├── CascadeEvaluator.php                         # Чистый PHP 8.6 вычислитель без I/O
│   │   └── ModuleSettingsContributor.php
│   ├── Events/
│   │   └── ConsumerRegistration.php
│   ├── Placements/
│   │   ├── PlacementSlot.php                            # эталон: plan-new/examples/sdk/Placements/PlacementContracts.php
│   │   ├── PlacementSurfaceMode.php
│   │   └── AppPlacementDescriptor.php
│   └── ValueObjects/
│       ├── UuidV7.php
│       ├── MoneyString.php
│       └── DateRangeValue.php
└── tests/
    └── Unit/
        ├── SdkZeroIoPurityTest.php
        ├── EntityRefValidationTest.php
        ├── PermissionKeyValidationTest.php
        └── CascadeEvaluatorTest.php
```

---
