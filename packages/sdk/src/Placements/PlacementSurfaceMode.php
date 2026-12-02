<?php

declare(strict_types=1);

namespace FlexCrm\Sdk\Placements;

/**
 * Rendering surface of a placement (`ADR-N24`, `CF-22`):
 *  - `native_vue`: first-party module component inside the shell;
 *  - `sandboxed_iframe`: third-party `verified_partner` app in a strict sandboxed iframe;
 *  - `server_action_modal`: server-driven action modal;
 *  - `federated_sibling_shell`: first-party separate-database sibling app (e.g. `iFina` / `aifina`).
 */
enum PlacementSurfaceMode: string
{
    case NATIVE_VUE = 'native_vue';
    case SANDBOXED_IFRAME = 'sandboxed_iframe';
    case SERVER_ACTION_MODAL = 'server_action_modal';
    case FEDERATED_SIBLING_SHELL = 'federated_sibling_shell';
}
