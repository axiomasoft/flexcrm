<?php

declare(strict_types=1);

namespace FlexCrm\Sdk;

/**
 * Contract for first-party native industry verticals (`modules/verticals/<Vertical>`, schema `vert_<slug>`).
 *
 * Enforces zero runtime DDL (the schema ships pre-installed in the golden template), zero
 * vertical-to-vertical imports and mandatory commercial slot gating (`app:<slug>`).
 */
interface VerticalModuleContract extends ModuleManifest
{
    /**
     * Snake-case vertical slug (e.g. `construction`, `hospitality`).
     */
    public function verticalSlug(): string;

    /**
     * Owned PostgreSQL schema in the form `vert_<slug>`.
     */
    public function verticalSchema(): string;

    /**
     * Commercial tariff slot in the form `app:<slug>` (e.g. `app:construction`).
     */
    public function requiredAppSlot(): string;

    /**
     * Repository-relative path of the vertical manifest validated against `app-manifest.v2.schema.json`.
     */
    public function appManifestPath(): string;
}
