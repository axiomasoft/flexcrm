// Автоматически из cases.json через examples/build.py.
const workspaceFixtures = {
  "profile": "F1.12/workspace-v1",
  "description": "Семантический оракул приёмки. Символы сопоставляются с синтетическими UUID на стенде.",
  "accounts": {
    "A": {
      "P": null,
      "B": "P",
      "C": "P",
      "D": "B"
    },
    "Z": {
      "P": null,
      "B": "P"
    }
  },
  "base": {
    "account": "A",
    "database": "A",
    "active": "B",
    "bound": "B",
    "actor": "U",
    "role": "manager",
    "current": true,
    "membership": true,
    "assigned": true,
    "permission": true,
    "entitlement": true,
    "resource": true,
    "visible": [
      "P",
      "B",
      "C",
      "D"
    ],
    "mode": "scoped",
    "target": "B",
    "targetAccount": "A",
    "domain": "sales",
    "operation": "read",
    "projectRequired": false,
    "projectMember": false,
    "nodeGrant": false,
    "retained": false,
    "fields": [
      "title"
    ],
    "requestedField": "title"
  },
  "cases": [
    [
      "B-read",
      {},
      true
    ],
    [
      "database-mismatch",
      {
        "database": "Z"
      },
      false
    ],
    [
      "other-account-same-alias",
      {
        "targetAccount": "Z"
      },
      false
    ],
    [
      "parent-admin-role",
      {
        "role": "company-admin",
        "active": "P",
        "bound": "P"
      },
      false
    ],
    [
      "child-admin-local",
      {
        "role": "company-admin"
      },
      true
    ],
    [
      "child-admin-parent",
      {
        "role": "company-admin",
        "target": "P"
      },
      false
    ],
    [
      "sibling-admin",
      {
        "role": "company-admin",
        "target": "C"
      },
      false
    ],
    [
      "parent-admin-child",
      {
        "role": "company-admin",
        "target": "D"
      },
      false
    ],
    [
      "binding-mismatch",
      {
        "bound": "C"
      },
      false
    ],
    [
      "assignment-revoked",
      {
        "assigned": false
      },
      false
    ],
    [
      "seat-removed",
      {
        "entitlement": false
      },
      false
    ],
    [
      "stale-generation",
      {
        "current": false
      },
      false
    ],
    [
      "removed-user",
      {
        "membership": false
      },
      false
    ],
    [
      "direct-link-denied",
      {
        "resource": false
      },
      false
    ],
    [
      "field-in-sort",
      {
        "requestedField": "margin",
        "operation": "sort"
      },
      false
    ],
    [
      "export-recheck",
      {
        "requestedField": "margin",
        "operation": "export"
      },
      false
    ],
    [
      "closed-stage",
      {
        "resource": false,
        "operation": "aggregate"
      },
      false
    ],
    [
      "read-own-subtree",
      {
        "mode": "holding_subtree",
        "target": "D",
        "holdingGrant": true,
        "branch": [
          "B",
          "D"
        ]
      },
      true
    ],
    [
      "missing-branch",
      {
        "mode": "holding_subtree",
        "target": "D",
        "holdingGrant": true
      },
      false
    ],
    [
      "empty-is-empty",
      {
        "mode": "holding_subtree",
        "target": "D",
        "holdingGrant": true,
        "branch": []
      },
      false
    ],
    [
      "outside-branch",
      {
        "mode": "holding_subtree",
        "target": "C",
        "holdingGrant": true,
        "branch": [
          "B",
          "D"
        ]
      },
      false
    ],
    [
      "branch-moved",
      {
        "mode": "holding_subtree",
        "target": "D",
        "holdingGrant": true,
        "branch": [
          "B"
        ]
      },
      false
    ],
    [
      "untrusted-holding",
      {
        "mode": "holding_all",
        "target": "C"
      },
      false
    ],
    [
      "explicit-report",
      {
        "mode": "holding_all",
        "target": "C",
        "holdingGrant": true,
        "operation": "aggregate"
      },
      true
    ],
    [
      "outside-visible",
      {
        "mode": "holding_all",
        "target": "C",
        "holdingGrant": true,
        "visible": [
          "B"
        ]
      },
      false
    ],
    [
      "no-cross-write",
      {
        "mode": "holding_all",
        "target": "C",
        "holdingGrant": true,
        "operation": "write"
      },
      false
    ],
    [
      "system-via-client",
      {
        "mode": "system"
      },
      false
    ],
    [
      "no-active",
      {
        "active": null,
        "bound": null
      },
      false
    ],
    [
      "project-only",
      {
        "domain": "tasks",
        "projectRequired": true,
        "projectMember": true
      },
      true
    ],
    [
      "project-revoked",
      {
        "domain": "tasks",
        "projectRequired": true,
        "projectMember": false
      },
      false
    ],
    [
      "project-chat",
      {
        "domain": "messenger",
        "projectRequired": true,
        "projectMember": true
      },
      true
    ],
    [
      "project-channel-alone",
      {
        "domain": "messenger",
        "projectRequired": true
      },
      false
    ],
    [
      "project-doc",
      {
        "domain": "files",
        "nodeGrant": true,
        "projectRequired": true,
        "projectMember": true
      },
      true
    ],
    [
      "missing-grant",
      {
        "domain": "files",
        "projectRequired": true,
        "projectMember": true
      },
      false
    ],
    [
      "grant-alone",
      {
        "domain": "files",
        "projectRequired": true,
        "nodeGrant": true
      },
      false
    ],
    [
      "old-revision",
      {
        "domain": "files",
        "nodeGrant": false,
        "retained": true
      },
      false
    ],
    [
      "drive-from-holding",
      {
        "domain": "files",
        "target": "D",
        "mode": "holding_all",
        "holdingGrant": true,
        "nodeGrant": true
      },
      false
    ],
    [
      "download-under-same-company",
      {
        "domain": "files",
        "nodeGrant": true,
        "operation": "download"
      },
      true
    ],
    [
      "old-claim-download",
      {
        "domain": "files",
        "nodeGrant": true,
        "operation": "download",
        "current": false
      },
      false
    ],
    [
      "revoked-notification",
      {
        "domain": "notifications",
        "operation": "deliver",
        "resource": false
      },
      false
    ],
    [
      "revoked-room",
      {
        "domain": "files",
        "operation": "subscribe",
        "current": false,
        "nodeGrant": true
      },
      false
    ],
    [
      "export-worker-after-switch",
      {
        "operation": "export",
        "current": false
      },
      false
    ],
    [
      "holding-announcement",
      {
        "domain": "feed",
        "target": null,
        "mode": "holding_all",
        "holdingGrant": true,
        "audience": "holding",
        "permission": true
      },
      true
    ],
    [
      "missing-audience",
      {
        "domain": "feed",
        "target": null,
        "mode": "holding_all",
        "holdingGrant": true
      },
      false
    ],
    [
      "untrusted-worker",
      {
        "domain": "feed",
        "operation": "publish",
        "assigned": false
      },
      false
    ],
    [
      "ai-no-delegation",
      {
        "domain": "ai",
        "delegated": false
      },
      false
    ],
    [
      "ai-revoked",
      {
        "domain": "ai",
        "delegated": true,
        "current": false
      },
      false
    ],
    [
      "ai-intersection",
      {
        "domain": "ai",
        "delegated": true,
        "permission": true
      },
      true
    ]
  ]
}
