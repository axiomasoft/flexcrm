<?php

declare(strict_types=1);

return [
    'schema_version' => 1,
    'cell' => 'files',
    'manifest_hash' => 'jcs-sha256-v1:99ba1ee64eb0b2fc0340321d19a17c5675413b3aed181d4ab794ef48e87154ef',
    'header_prefix' => 'FlexCrm-',
    'mcp_protocol_version' => '2026-03-26',
    'modules' => [
        'collab' => [
            'module_slug' => 'collab',
            'cell_id' => 'files',
            'composer_package' => 'flexcrm/mod-collab',
            'owned_schemas' => [
                'collab',
            ],
            'operation_ids' => [
                'collab.comments.index',
                'collab.comments.store',
                'collab.documents.describe',
                'collab.documents.read_excerpt',
                'collab.documents.search_content',
                'collab.proposals.commit',
                'collab.proposals.get_status',
                'collab.suggestions.store',
                'files.documents.apply_proposal',
                'files.documents.get_read_snapshot',
                'files.nodes.create_collab_document',
            ],
            'permission_keys' => [],
            'event_consumers' => [],
            'placements' => [],
        ],
        'document_templates' => [
            'module_slug' => 'document_templates',
            'cell_id' => 'files',
            'composer_package' => 'flexcrm/mod-document-templates',
            'owned_schemas' => [
                'templates',
            ],
            'operation_ids' => [
                'files.revisions.commit_rendered',
                'files.templates.render_to_folder',
                'templates.templates.describe_variables',
                'templates.templates.list',
                'templates.templates.render_from_entity',
            ],
            'permission_keys' => [],
            'event_consumers' => [],
            'placements' => [],
        ],
        'document_vault' => [
            'module_slug' => 'document_vault',
            'cell_id' => 'files',
            'composer_package' => 'flexcrm/mod-document-vault',
            'owned_schemas' => [
                'vault',
            ],
            'operation_ids' => [
                'files.acl.evaluate_batch',
                'files.blobs.bind_pointer',
                'files.drives.ensure_entity_drive',
                'files.entities.exists_batch',
                'files.entities.get_summary_batch',
                'files.entities.resolve_access_batch',
                'files.folders.create',
                'files.folders.list',
                'files.legal_hold.place',
                'files.legal_hold.release',
                'files.nodes.copy_to_entity_drive',
                'files.nodes.detach_pointers',
                'files.nodes.get_meta',
                'files.nodes.get_meta_batch',
                'files.nodes.move',
                'files.nodes.promote_from_personal_drive',
                'files.nodes.request_erasure',
                'files.nodes.search',
                'files.nodes.update_grant',
                'files.uploads.create_session',
            ],
            'permission_keys' => [],
            'event_consumers' => [],
            'placements' => [],
        ],
        'spreadsheets' => [
            'module_slug' => 'spreadsheets',
            'cell_id' => 'files',
            'composer_package' => 'flexcrm/mod-spreadsheets',
            'owned_schemas' => [
                'sheets',
            ],
            'operation_ids' => [
                'files.nodes.create_univer_sheet',
                'sheets.ranges.export_csv',
                'sheets.ranges.read',
                'sheets.workbooks.apply_proposal',
                'sheets.workbooks.describe',
            ],
            'permission_keys' => [],
            'event_consumers' => [],
            'placements' => [],
        ],
    ],
    'operations' => [
        'collab.comments.index' => [
            'operation_id' => 'collab.comments.index',
            'module_slug' => 'collab',
            'handler_class' => 'FlexCrm\\Modules\\Collab\\Application\\Queries\\ListDocumentCommentsQuery',
            'input_class' => 'FlexCrm\\Modules\\Collab\\Application\\Dtos\\ListDocumentCommentsInput',
            'output_class' => 'FlexCrm\\Modules\\Collab\\Application\\Dtos\\CollabPayloadOutput',
            'mutation' => false,
            'idempotency_policy' => 'none',
            'hitl_policy' => 'none',
            'transactional' => true,
            'default_timeout_ms' => 5000,
            'summary' => 'List up to 50 anchored review comment threads with active/orphaned status',
            'rest' => [
                'method' => 'GET',
                'path' => '/api/v1/docs/{id}/comments',
                'version' => 'v1',
                'successStatus' => 200,
                'middleware' => [],
            ],
            'wire' => [
                'method' => 'POST',
                'path' => '/internal/v1/collab/comments/list',
                'allowedCallers' => [
                    'ai',
                    'files',
                ],
                'mutation' => false,
                'minCallerBudgetMs' => 201,
                'minReceiverBudgetMs' => 151,
            ],
            'mcp' => [
                'name' => 'office_list_comments',
                'description' => 'List up to 50 comment threads on a collaborative document with active or orphaned anchor status.',
                'readOnlyHint' => true,
                'destructiveHint' => false,
                'idempotentHint' => false,
                'openWorldHint' => false,
                'pinnedDiscovery' => false,
            ],
            'entitlements' => [
                [
                    'appSlot' => 'addon:collab',
                    'featureKey' => 'files.collab.enabled',
                    'minRemaining' => 1,
                    'quotaKey' => null,
                    'requiresUserSeat' => false,
                ],
            ],
            'permissions' => [
                [
                    'entityType' => null,
                    'permissionKey' => 'files.document.read',
                    'resourceParam' => null,
                ],
            ],
            'input_schema' => [
                '$schema' => 'https://json-schema.org/draft/2020-12/schema',
                'additionalProperties' => false,
                'properties' => [
                    'cursor' => [
                        'type' => [
                            'string',
                            'null',
                        ],
                    ],
                    'id' => [
                        'type' => 'string',
                    ],
                    'limit' => [
                        'type' => 'integer',
                    ],
                ],
                'required' => [
                    'id',
                ],
                'type' => 'object',
            ],
            'output_schema' => [
                '$schema' => 'https://json-schema.org/draft/2020-12/schema',
                'additionalProperties' => false,
                'properties' => [
                    'headers' => [
                        'additionalProperties' => [
                            'type' => 'string',
                        ],
                        'type' => 'object',
                    ],
                    'payload' => [
                        'additionalProperties' => [
                            'type' => [
                                'string',
                                'integer',
                                'boolean',
                                'object',
                                'array',
                                'null',
                            ],
                        ],
                        'type' => 'object',
                    ],
                    'statusCode' => [
                        'type' => 'integer',
                    ],
                ],
                'type' => 'object',
            ],
            'contract_hash' => 'jcs-sha256-v1:c541bb041249f3e80c6d3749ea8ad6fec87017437b6257b94f8a5b1d4cf15ee0',
        ],
        'collab.comments.store' => [
            'operation_id' => 'collab.comments.store',
            'module_slug' => 'collab',
            'handler_class' => 'FlexCrm\\Modules\\Collab\\Application\\Actions\\AddDocumentCommentAction',
            'input_class' => 'FlexCrm\\Modules\\Collab\\Application\\Actions\\AddMcpDocumentCommentInput',
            'output_class' => 'FlexCrm\\Modules\\Collab\\Application\\Dtos\\CollabPayloadOutput',
            'mutation' => true,
            'idempotency_policy' => 'required_jcs_24h',
            'hitl_policy' => 'optional_elicitation',
            'transactional' => true,
            'default_timeout_ms' => 5000,
            'summary' => 'Add an anchored review comment to a document',
            'rest' => [
                'method' => 'POST',
                'path' => '/api/v1/docs/{id}/comments',
                'version' => 'v1',
                'successStatus' => 201,
                'middleware' => [],
            ],
            'wire' => [
                'method' => 'POST',
                'path' => '/internal/v1/collab/comments/add',
                'allowedCallers' => [
                    'ai',
                    'files',
                ],
                'mutation' => true,
                'minCallerBudgetMs' => 201,
                'minReceiverBudgetMs' => 151,
            ],
            'mcp' => [
                'name' => 'office_add_comment',
                'description' => 'Add an anchored review comment referencing target_block_id and quoted_text via RelativePosition.',
                'readOnlyHint' => false,
                'destructiveHint' => false,
                'idempotentHint' => false,
                'openWorldHint' => false,
                'pinnedDiscovery' => false,
            ],
            'entitlements' => [
                [
                    'appSlot' => 'addon:collab',
                    'featureKey' => 'files.collab.enabled',
                    'minRemaining' => 1,
                    'quotaKey' => null,
                    'requiresUserSeat' => false,
                ],
            ],
            'permissions' => [
                [
                    'entityType' => null,
                    'permissionKey' => 'files.document.comment',
                    'resourceParam' => null,
                ],
            ],
            'input_schema' => [
                '$schema' => 'https://json-schema.org/draft/2020-12/schema',
                'additionalProperties' => false,
                'properties' => [
                    'body' => [
                        'type' => 'string',
                    ],
                    'nodeId' => [
                        'type' => 'string',
                    ],
                    'quotedText' => [
                        'type' => 'string',
                    ],
                    'relativePosition' => [
                        'type' => 'string',
                    ],
                    'targetBlockId' => [
                        'type' => 'string',
                    ],
                ],
                'required' => [
                    'nodeId',
                    'targetBlockId',
                    'quotedText',
                    'body',
                    'relativePosition',
                ],
                'type' => 'object',
            ],
            'output_schema' => [
                '$schema' => 'https://json-schema.org/draft/2020-12/schema',
                'additionalProperties' => false,
                'properties' => [
                    'headers' => [
                        'additionalProperties' => [
                            'type' => 'string',
                        ],
                        'type' => 'object',
                    ],
                    'payload' => [
                        'additionalProperties' => [
                            'type' => [
                                'string',
                                'integer',
                                'boolean',
                                'object',
                                'array',
                                'null',
                            ],
                        ],
                        'type' => 'object',
                    ],
                    'statusCode' => [
                        'type' => 'integer',
                    ],
                ],
                'type' => 'object',
            ],
            'contract_hash' => 'jcs-sha256-v1:0e45ea3269506db0927909b97a03e87c5d88464de275c0d781c2b24b9a79ae84',
        ],
        'collab.documents.describe' => [
            'operation_id' => 'collab.documents.describe',
            'module_slug' => 'collab',
            'handler_class' => 'FlexCrm\\Modules\\Collab\\Application\\Queries\\DescribeDocumentQuery',
            'input_class' => 'FlexCrm\\Modules\\Collab\\Application\\Queries\\DescribeDocumentInput',
            'output_class' => 'FlexCrm\\Modules\\Collab\\Application\\Queries\\DescribeDocumentOutput',
            'mutation' => false,
            'idempotency_policy' => 'none',
            'hitl_policy' => 'none',
            'transactional' => true,
            'default_timeout_ms' => 5000,
            'summary' => 'Describe a collaborative document structure, revision_id, and suggestions counter.',
            'rest' => [
                'method' => 'GET',
                'path' => '/api/v1/collab/documents/{nodeId}/describe',
                'version' => 'v1',
                'successStatus' => 200,
                'middleware' => [],
            ],
            'wire' => [
                'method' => 'POST',
                'path' => '/internal/v1/collab/documents/describe',
                'allowedCallers' => [
                    'ai',
                    'files',
                ],
                'mutation' => false,
                'minCallerBudgetMs' => 201,
                'minReceiverBudgetMs' => 151,
            ],
            'mcp' => [
                'name' => 'office_describe_document',
                'description' => 'Describe a visible collaborative document: headings, revision_id, and open suggestions count.',
                'readOnlyHint' => true,
                'destructiveHint' => false,
                'idempotentHint' => false,
                'openWorldHint' => false,
                'pinnedDiscovery' => false,
            ],
            'entitlements' => [
                [
                    'appSlot' => 'addon:collab',
                    'featureKey' => 'collab.core.enabled',
                    'minRemaining' => 1,
                    'quotaKey' => null,
                    'requiresUserSeat' => false,
                ],
            ],
            'permissions' => [
                [
                    'entityType' => null,
                    'permissionKey' => 'collab.document.view',
                    'resourceParam' => null,
                ],
            ],
            'input_schema' => [
                '$schema' => 'https://json-schema.org/draft/2020-12/schema',
                'additionalProperties' => false,
                'properties' => [
                    'nodeId' => [
                        'type' => 'string',
                    ],
                ],
                'required' => [
                    'nodeId',
                ],
                'type' => 'object',
            ],
            'output_schema' => [
                '$schema' => 'https://json-schema.org/draft/2020-12/schema',
                'additionalProperties' => false,
                'properties' => [
                    'headings' => [
                        'items' => [
                            'additionalProperties' => false,
                            'properties' => [
                                'block_id' => [
                                    'type' => 'string',
                                ],
                                'level' => [
                                    'type' => 'integer',
                                ],
                                'title' => [
                                    'type' => 'string',
                                ],
                            ],
                            'required' => [
                                'block_id',
                                'level',
                                'title',
                            ],
                            'type' => 'object',
                        ],
                        'type' => 'array',
                    ],
                    'legalHoldActive' => [
                        'type' => 'boolean',
                    ],
                    'nodeId' => [
                        'type' => 'string',
                    ],
                    'revisionId' => [
                        'type' => 'string',
                    ],
                    'suggestionsCount' => [
                        'type' => 'integer',
                    ],
                ],
                'required' => [
                    'nodeId',
                    'revisionId',
                    'headings',
                    'suggestionsCount',
                ],
                'type' => 'object',
            ],
            'contract_hash' => 'jcs-sha256-v1:950c60baddccb9b8a908fe31b905390d850cd29a373932646a96c4e06f02831f',
        ],
        'collab.documents.read_excerpt' => [
            'operation_id' => 'collab.documents.read_excerpt',
            'module_slug' => 'collab',
            'handler_class' => 'FlexCrm\\Modules\\Collab\\Application\\Queries\\ReadDocumentExcerptQuery',
            'input_class' => 'FlexCrm\\Modules\\Collab\\Application\\Queries\\ReadDocumentExcerptInput',
            'output_class' => 'FlexCrm\\Modules\\Collab\\Application\\Queries\\ReadDocumentExcerptOutput',
            'mutation' => false,
            'idempotency_policy' => 'none',
            'hitl_policy' => 'none',
            'transactional' => true,
            'default_timeout_ms' => 5000,
            'summary' => 'Read a document excerpt (<= 4000 tokens) and issue a 900s AEAD read_token.',
            'rest' => [
                'method' => 'GET',
                'path' => '/api/v1/collab/documents/{nodeId}/excerpt',
                'version' => 'v1',
                'successStatus' => 200,
                'middleware' => [],
            ],
            'wire' => [
                'method' => 'POST',
                'path' => '/internal/v1/collab/documents/read-excerpt',
                'allowedCallers' => [
                    'ai',
                    'files',
                ],
                'mutation' => false,
                'minCallerBudgetMs' => 201,
                'minReceiverBudgetMs' => 151,
            ],
            'mcp' => [
                'name' => 'office_read_document_excerpt',
                'description' => 'Read a collaborative document excerpt (max 4000 tokens) with a 900s AEAD read_token.',
                'readOnlyHint' => true,
                'destructiveHint' => false,
                'idempotentHint' => false,
                'openWorldHint' => false,
                'pinnedDiscovery' => false,
            ],
            'entitlements' => [
                [
                    'appSlot' => 'addon:collab',
                    'featureKey' => 'collab.core.enabled',
                    'minRemaining' => 1,
                    'quotaKey' => null,
                    'requiresUserSeat' => false,
                ],
            ],
            'permissions' => [
                [
                    'entityType' => null,
                    'permissionKey' => 'collab.document.view',
                    'resourceParam' => null,
                ],
            ],
            'input_schema' => [
                '$schema' => 'https://json-schema.org/draft/2020-12/schema',
                'additionalProperties' => false,
                'properties' => [
                    'blockId' => [
                        'type' => [
                            'string',
                            'null',
                        ],
                    ],
                    'nodeId' => [
                        'type' => 'string',
                    ],
                ],
                'required' => [
                    'nodeId',
                ],
                'type' => 'object',
            ],
            'output_schema' => [
                '$schema' => 'https://json-schema.org/draft/2020-12/schema',
                'additionalProperties' => false,
                'properties' => [
                    'estimatedTokens' => [
                        'type' => 'integer',
                    ],
                    'excerpt' => [
                        'type' => 'string',
                    ],
                    'expiresAt' => [
                        'type' => 'string',
                    ],
                    'nodeId' => [
                        'type' => 'string',
                    ],
                    'readToken' => [
                        'type' => 'string',
                    ],
                    'revisionId' => [
                        'type' => 'string',
                    ],
                ],
                'required' => [
                    'nodeId',
                    'excerpt',
                    'readToken',
                    'expiresAt',
                    'revisionId',
                    'estimatedTokens',
                ],
                'type' => 'object',
            ],
            'contract_hash' => 'jcs-sha256-v1:d8c9dbde20a9403b1a8bdc3a46d1179580a9b59521506942238bfa2471092b92',
        ],
        'collab.documents.search_content' => [
            'operation_id' => 'collab.documents.search_content',
            'module_slug' => 'collab',
            'handler_class' => 'FlexCrm\\Modules\\Collab\\Application\\Queries\\SearchDocumentContentQuery',
            'input_class' => 'FlexCrm\\Modules\\Collab\\Application\\Queries\\SearchDocumentContentInput',
            'output_class' => 'FlexCrm\\Modules\\Collab\\Application\\Queries\\SearchDocumentContentOutput',
            'mutation' => false,
            'idempotency_policy' => 'none',
            'hitl_policy' => 'none',
            'transactional' => true,
            'default_timeout_ms' => 5000,
            'summary' => 'Search content fragments in visible collaborative documents.',
            'rest' => [
                'method' => 'GET',
                'path' => '/api/v1/collab/documents/{nodeId}/search',
                'version' => 'v1',
                'successStatus' => 200,
                'middleware' => [],
            ],
            'wire' => [
                'method' => 'POST',
                'path' => '/internal/v1/collab/documents/search-content',
                'allowedCallers' => [
                    'ai',
                    'files',
                ],
                'mutation' => false,
                'minCallerBudgetMs' => 201,
                'minReceiverBudgetMs' => 151,
            ],
            'mcp' => [
                'name' => 'office_search_content',
                'description' => 'Search text fragments in visible Office documents (up to 20 fragments with block_id, max 3000 tokens).',
                'readOnlyHint' => true,
                'destructiveHint' => false,
                'idempotentHint' => false,
                'openWorldHint' => false,
                'pinnedDiscovery' => false,
            ],
            'entitlements' => [
                [
                    'appSlot' => 'addon:collab',
                    'featureKey' => 'collab.core.enabled',
                    'minRemaining' => 1,
                    'quotaKey' => null,
                    'requiresUserSeat' => false,
                ],
            ],
            'permissions' => [
                [
                    'entityType' => null,
                    'permissionKey' => 'collab.document.view',
                    'resourceParam' => null,
                ],
            ],
            'input_schema' => [
                '$schema' => 'https://json-schema.org/draft/2020-12/schema',
                'additionalProperties' => false,
                'properties' => [
                    'limit' => [
                        'type' => 'integer',
                    ],
                    'nodeId' => [
                        'type' => [
                            'string',
                            'null',
                        ],
                    ],
                    'query' => [
                        'type' => 'string',
                    ],
                ],
                'required' => [
                    'query',
                ],
                'type' => 'object',
            ],
            'output_schema' => [
                '$schema' => 'https://json-schema.org/draft/2020-12/schema',
                'additionalProperties' => false,
                'properties' => [
                    'estimatedTokens' => [
                        'type' => 'integer',
                    ],
                    'fragments' => [
                        'items' => [
                            'additionalProperties' => false,
                            'properties' => [
                                'block_id' => [
                                    'type' => 'string',
                                ],
                                'node_id' => [
                                    'type' => [
                                        'string',
                                        'null',
                                    ],
                                ],
                                'text' => [
                                    'type' => 'string',
                                ],
                            ],
                            'required' => [
                                'block_id',
                                'text',
                            ],
                            'type' => 'object',
                        ],
                        'type' => 'array',
                    ],
                ],
                'required' => [
                    'fragments',
                    'estimatedTokens',
                ],
                'type' => 'object',
            ],
            'contract_hash' => 'jcs-sha256-v1:b036fdeb6e7928627ae35e1e78ab8bbed5972bca931ac731d322adbd3efae32e',
        ],
        'collab.proposals.commit' => [
            'operation_id' => 'collab.proposals.commit',
            'module_slug' => 'collab',
            'handler_class' => 'FlexCrm\\Modules\\Collab\\Application\\Actions\\CommitDocumentProposalAction',
            'input_class' => 'FlexCrm\\Modules\\Collab\\Application\\Actions\\CommitDocumentProposalInput',
            'output_class' => 'FlexCrm\\Modules\\Collab\\Application\\Actions\\CommitDocumentProposalOutput',
            'mutation' => true,
            'idempotency_policy' => 'required_jcs_24h',
            'hitl_policy' => 'required_confirmation_gate',
            'transactional' => true,
            'default_timeout_ms' => 5000,
            'summary' => 'Commit an approved document proposal with one-time server clientID and HITL gate.',
            'rest' => [
                'method' => 'POST',
                'path' => '/api/v1/collab/proposals/{proposalId}/commit',
                'version' => 'v1',
                'successStatus' => 200,
                'middleware' => [],
            ],
            'wire' => [
                'method' => 'POST',
                'path' => '/internal/v1/collab/proposals/commit',
                'allowedCallers' => [
                    'ai',
                    'files',
                ],
                'mutation' => true,
                'minCallerBudgetMs' => 201,
                'minReceiverBudgetMs' => 151,
            ],
            'mcp' => [
                'name' => 'office_commit_document_proposal',
                'description' => 'Commit an approved document proposal using a one-time server clientID after human confirmation.',
                'readOnlyHint' => false,
                'destructiveHint' => true,
                'idempotentHint' => true,
                'openWorldHint' => false,
                'pinnedDiscovery' => false,
            ],
            'entitlements' => [
                [
                    'appSlot' => 'addon:collab',
                    'featureKey' => 'collab.core.enabled',
                    'minRemaining' => 1,
                    'quotaKey' => null,
                    'requiresUserSeat' => false,
                ],
            ],
            'permissions' => [
                [
                    'entityType' => null,
                    'permissionKey' => 'collab.document.commit',
                    'resourceParam' => null,
                ],
            ],
            'input_schema' => [
                '$schema' => 'https://json-schema.org/draft/2020-12/schema',
                'additionalProperties' => false,
                'properties' => [
                    'confirmationToken' => [
                        'type' => [
                            'string',
                            'null',
                        ],
                    ],
                    'digest' => [
                        'type' => [
                            'string',
                            'null',
                        ],
                    ],
                    'proposalId' => [
                        'type' => 'string',
                    ],
                ],
                'required' => [
                    'proposalId',
                ],
                'type' => 'object',
            ],
            'output_schema' => [
                '$schema' => 'https://json-schema.org/draft/2020-12/schema',
                'additionalProperties' => false,
                'properties' => [
                    'journalId' => [
                        'type' => 'string',
                    ],
                    'outboxEvent' => [
                        'type' => 'string',
                    ],
                    'proposalId' => [
                        'type' => 'string',
                    ],
                    'revisionId' => [
                        'type' => 'string',
                    ],
                    'serverClientId' => [
                        'type' => 'integer',
                    ],
                ],
                'required' => [
                    'proposalId',
                    'revisionId',
                    'journalId',
                    'serverClientId',
                    'outboxEvent',
                ],
                'type' => 'object',
            ],
            'contract_hash' => 'jcs-sha256-v1:b5bb2a2745dfdfc95eec437fe26e6610d185be66bc1789375b9a3221e97d2b56',
        ],
        'collab.proposals.get_status' => [
            'operation_id' => 'collab.proposals.get_status',
            'module_slug' => 'collab',
            'handler_class' => 'FlexCrm\\Modules\\Collab\\Application\\Queries\\GetProposalStatusQuery',
            'input_class' => 'FlexCrm\\Modules\\Collab\\Application\\Queries\\GetProposalStatusInput',
            'output_class' => 'FlexCrm\\Modules\\Collab\\Application\\Queries\\GetProposalStatusOutput',
            'mutation' => false,
            'idempotency_policy' => 'none',
            'hitl_policy' => 'none',
            'transactional' => true,
            'default_timeout_ms' => 5000,
            'summary' => 'Read the state of an authorized proposal and its optimistic concurrency marker.',
            'rest' => [
                'method' => 'GET',
                'path' => '/api/v1/collab/proposals/{proposalId}',
                'version' => 'v1',
                'successStatus' => 200,
                'middleware' => [],
            ],
            'wire' => [
                'method' => 'POST',
                'path' => '/internal/v1/collab/proposals/get-status',
                'allowedCallers' => [
                    'ai',
                    'files',
                ],
                'mutation' => false,
                'minCallerBudgetMs' => 201,
                'minReceiverBudgetMs' => 151,
            ],
            'mcp' => [
                'name' => 'office_get_proposal_status',
                'description' => 'Read the state of an authorized proposal and its optimistic concurrency marker.',
                'readOnlyHint' => true,
                'destructiveHint' => false,
                'idempotentHint' => false,
                'openWorldHint' => false,
                'pinnedDiscovery' => false,
            ],
            'entitlements' => [
                [
                    'appSlot' => 'addon:collab',
                    'featureKey' => 'collab.core.enabled',
                    'minRemaining' => 1,
                    'quotaKey' => null,
                    'requiresUserSeat' => false,
                ],
            ],
            'permissions' => [
                [
                    'entityType' => null,
                    'permissionKey' => 'collab.document.view',
                    'resourceParam' => null,
                ],
            ],
            'input_schema' => [
                '$schema' => 'https://json-schema.org/draft/2020-12/schema',
                'additionalProperties' => false,
                'properties' => [
                    'nodeId' => [
                        'type' => 'string',
                    ],
                    'proposalId' => [
                        'type' => 'string',
                    ],
                ],
                'required' => [
                    'nodeId',
                    'proposalId',
                ],
                'type' => 'object',
            ],
            'output_schema' => [
                '$schema' => 'https://json-schema.org/draft/2020-12/schema',
                'additionalProperties' => false,
                'properties' => [
                    'anchorStatus' => [
                        'type' => 'string',
                    ],
                    'nodeId' => [
                        'type' => 'string',
                    ],
                    'occRevisionId' => [
                        'type' => 'string',
                    ],
                    'proposalId' => [
                        'type' => 'string',
                    ],
                    'status' => [
                        'type' => 'string',
                    ],
                ],
                'required' => [
                    'nodeId',
                    'proposalId',
                    'status',
                    'occRevisionId',
                    'anchorStatus',
                ],
                'type' => 'object',
            ],
            'contract_hash' => 'jcs-sha256-v1:284585e95d63e62fee57e8831959180ed58fedea6198b6389911181e377984a1',
        ],
        'collab.suggestions.store' => [
            'operation_id' => 'collab.suggestions.store',
            'module_slug' => 'collab',
            'handler_class' => 'FlexCrm\\Modules\\Collab\\Application\\Actions\\ProposeDocumentEditAction',
            'input_class' => 'FlexCrm\\Modules\\Collab\\Application\\Actions\\ProposeMcpDocumentEditInput',
            'output_class' => 'FlexCrm\\Modules\\Collab\\Application\\Dtos\\CollabPayloadOutput',
            'mutation' => true,
            'idempotency_policy' => 'required_jcs_24h',
            'hitl_policy' => 'optional_elicitation',
            'transactional' => true,
            'default_timeout_ms' => 5000,
            'summary' => 'Propose a tracked edit suggestion on a document without mutating live Y.Doc',
            'rest' => [
                'method' => 'POST',
                'path' => '/api/v1/docs/{id}/suggestions',
                'version' => 'v1',
                'successStatus' => 201,
                'middleware' => [],
            ],
            'wire' => [
                'method' => 'POST',
                'path' => '/internal/v1/collab/documents/propose-edit',
                'allowedCallers' => [
                    'ai',
                    'files',
                ],
                'mutation' => true,
                'minCallerBudgetMs' => 201,
                'minReceiverBudgetMs' => 151,
            ],
            'mcp' => [
                'name' => 'office_propose_document_edit',
                'description' => 'Draft an unapplied edit proposal in files.v_document_suggestions with Y.encodeRelativePosition anchors without mutating live Y.Doc.',
                'readOnlyHint' => false,
                'destructiveHint' => false,
                'idempotentHint' => false,
                'openWorldHint' => false,
                'pinnedDiscovery' => false,
            ],
            'entitlements' => [
                [
                    'appSlot' => 'addon:collab',
                    'featureKey' => 'files.collab.enabled',
                    'minRemaining' => 1,
                    'quotaKey' => null,
                    'requiresUserSeat' => false,
                ],
            ],
            'permissions' => [
                [
                    'entityType' => null,
                    'permissionKey' => 'files.document.suggest',
                    'resourceParam' => null,
                ],
            ],
            'input_schema' => [
                '$schema' => 'https://json-schema.org/draft/2020-12/schema',
                'additionalProperties' => false,
                'properties' => [
                    'expected' => [
                        'type' => 'string',
                    ],
                    'nodeId' => [
                        'type' => 'string',
                    ],
                    'proposalId' => [
                        'type' => [
                            'string',
                            'null',
                        ],
                    ],
                    'readToken' => [
                        'type' => 'string',
                    ],
                    'replacement' => [
                        'type' => 'string',
                    ],
                    'targetBlockId' => [
                        'type' => 'string',
                    ],
                    'yjsAnchorEnd' => [
                        'type' => 'string',
                    ],
                    'yjsAnchorStart' => [
                        'type' => 'string',
                    ],
                ],
                'required' => [
                    'nodeId',
                    'readToken',
                    'targetBlockId',
                    'expected',
                    'replacement',
                    'yjsAnchorStart',
                    'yjsAnchorEnd',
                ],
                'type' => 'object',
            ],
            'output_schema' => [
                '$schema' => 'https://json-schema.org/draft/2020-12/schema',
                'additionalProperties' => false,
                'properties' => [
                    'headers' => [
                        'additionalProperties' => [
                            'type' => 'string',
                        ],
                        'type' => 'object',
                    ],
                    'payload' => [
                        'additionalProperties' => [
                            'type' => [
                                'string',
                                'integer',
                                'boolean',
                                'object',
                                'array',
                                'null',
                            ],
                        ],
                        'type' => 'object',
                    ],
                    'statusCode' => [
                        'type' => 'integer',
                    ],
                ],
                'type' => 'object',
            ],
            'contract_hash' => 'jcs-sha256-v1:4b50e6de29a5bbade341c0d22733e2fa29cf0e5013702035dde97a94e6b5bb34',
        ],
        'files.acl.evaluate_batch' => [
            'operation_id' => 'files.acl.evaluate_batch',
            'module_slug' => 'document_vault',
            'handler_class' => 'FlexCrm\\Modules\\DocumentVault\\Application\\Queries\\EvaluateFilesAclBatchQuery',
            'input_class' => 'FlexCrm\\Modules\\DocumentVault\\Application\\Queries\\EvaluateFilesAclBatchInput',
            'output_class' => 'FlexCrm\\Modules\\DocumentVault\\Application\\Queries\\EvaluateFilesAclBatchOutput',
            'mutation' => false,
            'idempotency_policy' => 'none',
            'hitl_policy' => 'none',
            'transactional' => true,
            'default_timeout_ms' => 5000,
            'summary' => 'Zero-Lag batch ACL evaluation for up to 40 RAG chunks per request.',
            'rest' => null,
            'wire' => [
                'method' => 'POST',
                'path' => '/internal/v1/files/acl/evaluate-batch',
                'allowedCallers' => [
                    'ai',
                    'crm',
                    'feed',
                    'messenger',
                ],
                'mutation' => false,
                'minCallerBudgetMs' => 201,
                'minReceiverBudgetMs' => 151,
            ],
            'mcp' => null,
            'entitlements' => [
                [
                    'appSlot' => 'plan:base',
                    'featureKey' => null,
                    'minRemaining' => 1,
                    'quotaKey' => null,
                    'requiresUserSeat' => false,
                ],
            ],
            'permissions' => [
                [
                    'entityType' => null,
                    'permissionKey' => 'wire.files.evaluate_acl',
                    'resourceParam' => null,
                ],
            ],
            'input_schema' => [
                '$schema' => 'https://json-schema.org/draft/2020-12/schema',
                'additionalProperties' => false,
                'properties' => [
                    'ability' => [
                        'type' => 'string',
                    ],
                    'expectedAccountId' => [
                        'type' => [
                            'string',
                            'null',
                        ],
                    ],
                    'expectedCompanyId' => [
                        'type' => [
                            'string',
                            'null',
                        ],
                    ],
                    'nodeIds' => [
                        'items' => [
                            'type' => 'string',
                        ],
                        'type' => 'array',
                    ],
                ],
                'required' => [
                    'nodeIds',
                ],
                'type' => 'object',
            ],
            'output_schema' => [
                '$schema' => 'https://json-schema.org/draft/2020-12/schema',
                'additionalProperties' => false,
                'properties' => [
                    'aclLsn' => [
                        'type' => 'string',
                    ],
                    'allowedIds' => [
                        'items' => [
                            'type' => 'string',
                        ],
                        'type' => 'array',
                    ],
                ],
                'required' => [
                    'allowedIds',
                    'aclLsn',
                ],
                'type' => 'object',
            ],
            'contract_hash' => 'jcs-sha256-v1:56bca8a8edc336d3f4bbb468f727f2c52c3a3c2b5e1dc1e174852a465cef4657',
        ],
        'files.blobs.bind_pointer' => [
            'operation_id' => 'files.blobs.bind_pointer',
            'module_slug' => 'document_vault',
            'handler_class' => 'FlexCrm\\Modules\\DocumentVault\\Application\\Actions\\BindBlobPointerAction',
            'input_class' => 'FlexCrm\\Modules\\DocumentVault\\Application\\Actions\\BindBlobPointerInput',
            'output_class' => 'FlexCrm\\Modules\\DocumentVault\\Application\\Actions\\BindBlobPointerOutput',
            'mutation' => true,
            'idempotency_policy' => 'required_jcs_24h',
            'hitl_policy' => 'none',
            'transactional' => true,
            'default_timeout_ms' => 5000,
            'summary' => 'Bind a malware-scanned clean blob pointer to a Vault node and revision.',
            'rest' => [
                'method' => 'POST',
                'path' => '/api/v1/files/blobs/bind-pointer',
                'version' => 'v1',
                'successStatus' => 200,
                'middleware' => [],
            ],
            'wire' => [
                'method' => 'POST',
                'path' => '/internal/v1/files/blobs/bind-pointer',
                'allowedCallers' => [
                    'crm',
                    'feed',
                    'files',
                    'messenger',
                ],
                'mutation' => true,
                'minCallerBudgetMs' => 201,
                'minReceiverBudgetMs' => 151,
            ],
            'mcp' => null,
            'entitlements' => [
                [
                    'appSlot' => 'plan:base',
                    'featureKey' => null,
                    'minRemaining' => 1,
                    'quotaKey' => null,
                    'requiresUserSeat' => false,
                ],
            ],
            'permissions' => [
                [
                    'entityType' => null,
                    'permissionKey' => 'files.node.create',
                    'resourceParam' => null,
                ],
            ],
            'input_schema' => [
                '$schema' => 'https://json-schema.org/draft/2020-12/schema',
                'additionalProperties' => false,
                'properties' => [
                    'expectedSha256' => [
                        'type' => [
                            'string',
                            'null',
                        ],
                    ],
                    'nodeId' => [
                        'type' => 'string',
                    ],
                    'ownerCell' => [
                        'type' => 'string',
                    ],
                    'ownerEntityId' => [
                        'type' => 'string',
                    ],
                    'ownerEntityType' => [
                        'type' => 'string',
                    ],
                    'revisionId' => [
                        'type' => 'string',
                    ],
                    'uploadId' => [
                        'type' => 'string',
                    ],
                ],
                'required' => [
                    'uploadId',
                    'nodeId',
                    'revisionId',
                ],
                'type' => 'object',
            ],
            'output_schema' => [
                '$schema' => 'https://json-schema.org/draft/2020-12/schema',
                'additionalProperties' => false,
                'properties' => [
                    'nodeId' => [
                        'type' => 'string',
                    ],
                    'outboxEvents' => [
                        'items' => [
                            'type' => 'string',
                        ],
                        'type' => 'array',
                    ],
                    'revisionId' => [
                        'type' => 'string',
                    ],
                    'scanStatus' => [
                        'type' => 'string',
                    ],
                    'vaulterRef' => [
                        'type' => 'string',
                    ],
                ],
                'required' => [
                    'vaulterRef',
                    'nodeId',
                    'revisionId',
                    'scanStatus',
                    'outboxEvents',
                ],
                'type' => 'object',
            ],
            'contract_hash' => 'jcs-sha256-v1:bbced88aa39e94f372587a3df22110a99b6412375662a8796ce3ea1e218b7711',
        ],
        'files.documents.apply_proposal' => [
            'operation_id' => 'files.documents.apply_proposal',
            'module_slug' => 'collab',
            'handler_class' => 'FlexCrm\\Modules\\Collab\\Application\\Actions\\ApplyDocumentProposalAction',
            'input_class' => 'FlexCrm\\Modules\\Collab\\Application\\Actions\\ApplyDocumentProposalInput',
            'output_class' => 'FlexCrm\\Modules\\Collab\\Application\\Actions\\ApplyDocumentProposalOutput',
            'mutation' => true,
            'idempotency_policy' => 'required_jcs_24h',
            'hitl_policy' => 'required_confirmation_gate',
            'transactional' => true,
            'default_timeout_ms' => 5000,
            'summary' => 'Apply or commit a document edit proposal with AEAD read_token, OCC, anchor, and LegalHold checks.',
            'rest' => null,
            'wire' => [
                'method' => 'POST',
                'path' => '/internal/v1/files/documents/apply-proposal',
                'allowedCallers' => [
                    'ai',
                ],
                'mutation' => true,
                'minCallerBudgetMs' => 201,
                'minReceiverBudgetMs' => 151,
            ],
            'mcp' => null,
            'entitlements' => [
                [
                    'appSlot' => 'addon:collab',
                    'featureKey' => null,
                    'minRemaining' => 1,
                    'quotaKey' => null,
                    'requiresUserSeat' => false,
                ],
            ],
            'permissions' => [
                [
                    'entityType' => null,
                    'permissionKey' => 'collab.document.suggest',
                    'resourceParam' => null,
                ],
            ],
            'input_schema' => [
                '$schema' => 'https://json-schema.org/draft/2020-12/schema',
                'additionalProperties' => false,
                'properties' => [
                    'approvedByUserId' => [
                        'type' => [
                            'string',
                            'null',
                        ],
                    ],
                    'commit' => [
                        'type' => 'boolean',
                    ],
                    'confirmationToken' => [
                        'type' => [
                            'string',
                            'null',
                        ],
                    ],
                    'digest' => [
                        'type' => 'string',
                    ],
                    'expectedRevisionId' => [
                        'type' => [
                            'string',
                            'null',
                        ],
                    ],
                    'nodeId' => [
                        'type' => 'string',
                    ],
                    'proposalId' => [
                        'type' => 'string',
                    ],
                    'readToken' => [
                        'type' => [
                            'string',
                            'null',
                        ],
                    ],
                ],
                'required' => [
                    'nodeId',
                    'proposalId',
                    'digest',
                ],
                'type' => 'object',
            ],
            'output_schema' => [
                '$schema' => 'https://json-schema.org/draft/2020-12/schema',
                'additionalProperties' => false,
                'properties' => [
                    'jcsIdempotencyKey' => [
                        'type' => 'string',
                    ],
                    'outboxEvent' => [
                        'type' => [
                            'string',
                            'null',
                        ],
                    ],
                    'proposalId' => [
                        'type' => 'string',
                    ],
                    'revisionId' => [
                        'type' => 'string',
                    ],
                    'serverClientId' => [
                        'type' => 'integer',
                    ],
                ],
                'required' => [
                    'proposalId',
                    'revisionId',
                    'jcsIdempotencyKey',
                    'serverClientId',
                ],
                'type' => 'object',
            ],
            'contract_hash' => 'jcs-sha256-v1:ff6373511124455f3003faabc9988bc5a5c99e37b6020819e6e306f2b94de04d',
        ],
        'files.documents.get_read_snapshot' => [
            'operation_id' => 'files.documents.get_read_snapshot',
            'module_slug' => 'collab',
            'handler_class' => 'FlexCrm\\Modules\\Collab\\Application\\Queries\\GetDocumentReadSnapshotQuery',
            'input_class' => 'FlexCrm\\Modules\\Collab\\Application\\Queries\\GetDocumentReadSnapshotInput',
            'output_class' => 'FlexCrm\\Modules\\Collab\\Application\\Queries\\GetDocumentReadSnapshotOutput',
            'mutation' => false,
            'idempotency_policy' => 'none',
            'hitl_policy' => 'none',
            'transactional' => true,
            'default_timeout_ms' => 5000,
            'summary' => 'Read a document snapshot from vaulter-collab-hub with AEAD read_token (TTL <= 900s).',
            'rest' => null,
            'wire' => [
                'method' => 'POST',
                'path' => '/internal/v1/files/documents/get-read-snapshot',
                'allowedCallers' => [
                    'ai',
                    'crm',
                ],
                'mutation' => false,
                'minCallerBudgetMs' => 201,
                'minReceiverBudgetMs' => 151,
            ],
            'mcp' => null,
            'entitlements' => [
                [
                    'appSlot' => 'addon:collab',
                    'featureKey' => null,
                    'minRemaining' => 1,
                    'quotaKey' => null,
                    'requiresUserSeat' => false,
                ],
            ],
            'permissions' => [
                [
                    'entityType' => null,
                    'permissionKey' => 'collab.document.view',
                    'resourceParam' => null,
                ],
            ],
            'input_schema' => [
                '$schema' => 'https://json-schema.org/draft/2020-12/schema',
                'additionalProperties' => false,
                'properties' => [
                    'cursor' => [
                        'type' => [
                            'string',
                            'null',
                        ],
                    ],
                    'limit' => [
                        'type' => 'integer',
                    ],
                    'nodeId' => [
                        'type' => 'string',
                    ],
                ],
                'required' => [
                    'nodeId',
                ],
                'type' => 'object',
            ],
            'output_schema' => [
                '$schema' => 'https://json-schema.org/draft/2020-12/schema',
                'additionalProperties' => false,
                'properties' => [
                    'excerpt' => [
                        'type' => 'string',
                    ],
                    'expiresAt' => [
                        'type' => 'string',
                    ],
                    'readToken' => [
                        'type' => 'string',
                    ],
                    'revisionId' => [
                        'type' => 'string',
                    ],
                ],
                'required' => [
                    'excerpt',
                    'readToken',
                    'expiresAt',
                    'revisionId',
                ],
                'type' => 'object',
            ],
            'contract_hash' => 'jcs-sha256-v1:d0a0a3d8befc0d2092fa19525b2175af7203cf244684d8760bf729bd0fe6bd25',
        ],
        'files.drives.ensure_entity_drive' => [
            'operation_id' => 'files.drives.ensure_entity_drive',
            'module_slug' => 'document_vault',
            'handler_class' => 'FlexCrm\\Modules\\DocumentVault\\Application\\Actions\\EnsureEntityDriveAction',
            'input_class' => 'FlexCrm\\Modules\\DocumentVault\\Application\\Actions\\EnsureEntityDriveInput',
            'output_class' => 'FlexCrm\\Modules\\DocumentVault\\Application\\Actions\\EnsureEntityDriveOutput',
            'mutation' => true,
            'idempotency_policy' => 'required_jcs_24h',
            'hitl_policy' => 'optional_elicitation',
            'transactional' => true,
            'default_timeout_ms' => 5000,
            'summary' => 'Idempotently ensure an entity drive exists for Company/Personal/Project/Entity DriveProfile.',
            'rest' => [
                'method' => 'POST',
                'path' => '/api/v1/files/drives/ensure-entity',
                'version' => 'v1',
                'successStatus' => 200,
                'middleware' => [],
            ],
            'wire' => [
                'method' => 'POST',
                'path' => '/internal/v1/files/drives/ensure-entity-drive',
                'allowedCallers' => [
                    'ai',
                    'central',
                    'crm',
                    'feed',
                    'files',
                    'messenger',
                ],
                'mutation' => true,
                'minCallerBudgetMs' => 201,
                'minReceiverBudgetMs' => 151,
            ],
            'mcp' => [
                'name' => 'files_ensure_entity_drive',
                'description' => 'Ensure an entity drive exists for the specified DriveProfile and entity.',
                'readOnlyHint' => false,
                'destructiveHint' => false,
                'idempotentHint' => true,
                'openWorldHint' => false,
                'pinnedDiscovery' => false,
            ],
            'entitlements' => [
                [
                    'appSlot' => 'plan:base',
                    'featureKey' => 'files.core.enabled',
                    'minRemaining' => 1,
                    'quotaKey' => null,
                    'requiresUserSeat' => false,
                ],
            ],
            'permissions' => [
                [
                    'entityType' => null,
                    'permissionKey' => 'files.drive.ensure',
                    'resourceParam' => null,
                ],
            ],
            'input_schema' => [
                '$schema' => 'https://json-schema.org/draft/2020-12/schema',
                'additionalProperties' => false,
                'properties' => [
                    'aclSeq' => [
                        'type' => 'integer',
                    ],
                    'entityArchived' => [
                        'type' => 'boolean',
                    ],
                    'entityId' => [
                        'type' => 'string',
                    ],
                    'entityType' => [
                        'type' => 'string',
                    ],
                    'includeGuestAccess' => [
                        'type' => 'boolean',
                    ],
                    'principalUrns' => [
                        'items' => [
                            'type' => 'string',
                        ],
                        'type' => 'array',
                    ],
                    'profile' => [
                        'type' => 'string',
                    ],
                    'seedFolders' => [
                        'items' => [
                            'type' => 'string',
                        ],
                        'type' => 'array',
                    ],
                ],
                'required' => [
                    'profile',
                    'entityType',
                    'entityId',
                ],
                'type' => 'object',
            ],
            'output_schema' => [
                '$schema' => 'https://json-schema.org/draft/2020-12/schema',
                'additionalProperties' => false,
                'properties' => [
                    'driveId' => [
                        'type' => 'string',
                    ],
                    'jcsDigest' => [
                        'type' => 'string',
                    ],
                    'outboxEvent' => [
                        'type' => 'string',
                    ],
                    'profileCode' => [
                        'type' => 'string',
                    ],
                    'rootNodeId' => [
                        'type' => 'string',
                    ],
                    'seedFolders' => [
                        'items' => [
                            'type' => 'string',
                        ],
                        'type' => 'array',
                    ],
                ],
                'required' => [
                    'driveId',
                    'rootNodeId',
                    'profileCode',
                    'seedFolders',
                    'jcsDigest',
                    'outboxEvent',
                ],
                'type' => 'object',
            ],
            'contract_hash' => 'jcs-sha256-v1:a6c50eafd5285b49490bfc029ef7e113d0f450cd3b8fc2ff161bd771593acd23',
        ],
        'files.entities.exists_batch' => [
            'operation_id' => 'files.entities.exists_batch',
            'module_slug' => 'document_vault',
            'handler_class' => 'FlexCrm\\Modules\\DocumentVault\\Application\\Queries\\CheckFilesExistBatchQuery',
            'input_class' => 'FlexCrm\\Modules\\DocumentVault\\Application\\Queries\\CheckFilesExistBatchInput',
            'output_class' => 'FlexCrm\\Modules\\DocumentVault\\Application\\Queries\\CheckFilesExistBatchOutput',
            'mutation' => false,
            'idempotency_policy' => 'none',
            'hitl_policy' => 'none',
            'transactional' => true,
            'default_timeout_ms' => 5000,
            'summary' => 'Check existence and 402-FZ/152-FZ LegalHold state of 1..100 Files entities.',
            'rest' => null,
            'wire' => [
                'method' => 'POST',
                'path' => '/internal/v1/files/entities/exists-batch',
                'allowedCallers' => [
                    'ai',
                    'central',
                    'crm',
                    'feed',
                    'messenger',
                ],
                'mutation' => false,
                'minCallerBudgetMs' => 201,
                'minReceiverBudgetMs' => 151,
            ],
            'mcp' => null,
            'entitlements' => [
                [
                    'appSlot' => 'plan:base',
                    'featureKey' => null,
                    'minRemaining' => 1,
                    'quotaKey' => null,
                    'requiresUserSeat' => false,
                ],
            ],
            'permissions' => [
                [
                    'entityType' => null,
                    'permissionKey' => 'wire.entities.exists',
                    'resourceParam' => null,
                ],
            ],
            'input_schema' => [
                '$schema' => 'https://json-schema.org/draft/2020-12/schema',
                'additionalProperties' => false,
                'properties' => [
                    'nodeIds' => [
                        'items' => [
                            'type' => 'string',
                        ],
                        'type' => 'array',
                    ],
                ],
                'required' => [
                    'nodeIds',
                ],
                'type' => 'object',
            ],
            'output_schema' => [
                '$defs' => [
                    'FilesEntityExistsItemDto' => [
                        'additionalProperties' => false,
                        'properties' => [
                            'exists' => [
                                'type' => 'boolean',
                            ],
                            'legalHoldActive' => [
                                'type' => 'boolean',
                            ],
                            'nodeId' => [
                                'type' => 'string',
                            ],
                        ],
                        'required' => [
                            'nodeId',
                            'exists',
                            'legalHoldActive',
                        ],
                        'type' => 'object',
                    ],
                ],
                '$schema' => 'https://json-schema.org/draft/2020-12/schema',
                'additionalProperties' => false,
                'properties' => [
                    'existingIds' => [
                        'items' => [
                            'type' => 'string',
                        ],
                        'type' => 'array',
                    ],
                    'items' => [
                        'items' => [
                            '$ref' => '#/$defs/FilesEntityExistsItemDto',
                        ],
                        'type' => 'array',
                    ],
                ],
                'required' => [
                    'existingIds',
                    'items',
                ],
                'type' => 'object',
            ],
            'contract_hash' => 'jcs-sha256-v1:d72bdbb115de0690e5bd01f0b08e0997fda94bd28153dd47ec018f3a8bb0fedc',
        ],
        'files.entities.get_summary_batch' => [
            'operation_id' => 'files.entities.get_summary_batch',
            'module_slug' => 'document_vault',
            'handler_class' => 'FlexCrm\\Modules\\DocumentVault\\Application\\Queries\\GetFilesSummaryBatchQuery',
            'input_class' => 'FlexCrm\\Modules\\DocumentVault\\Application\\Queries\\GetFilesSummaryBatchInput',
            'output_class' => 'FlexCrm\\Modules\\DocumentVault\\Application\\Queries\\GetFilesSummaryBatchOutput',
            'mutation' => false,
            'idempotency_policy' => 'none',
            'hitl_policy' => 'none',
            'transactional' => true,
            'default_timeout_ms' => 5000,
            'summary' => 'Return FLS-projected preview cards or RedactedEntityBadge for 1..100 Files entities.',
            'rest' => null,
            'wire' => [
                'method' => 'POST',
                'path' => '/internal/v1/files/entities/get-summary-batch',
                'allowedCallers' => [
                    'ai',
                    'crm',
                    'feed',
                    'messenger',
                ],
                'mutation' => false,
                'minCallerBudgetMs' => 201,
                'minReceiverBudgetMs' => 151,
            ],
            'mcp' => null,
            'entitlements' => [
                [
                    'appSlot' => 'plan:base',
                    'featureKey' => null,
                    'minRemaining' => 1,
                    'quotaKey' => null,
                    'requiresUserSeat' => false,
                ],
            ],
            'permissions' => [
                [
                    'entityType' => null,
                    'permissionKey' => 'wire.entities.get_summary',
                    'resourceParam' => null,
                ],
            ],
            'input_schema' => [
                '$defs' => [
                    'FilesSummaryRefDto' => [
                        'additionalProperties' => false,
                        'properties' => [
                            'id' => [
                                'type' => 'string',
                            ],
                            'type' => [
                                'type' => 'string',
                            ],
                        ],
                        'required' => [
                            'type',
                            'id',
                        ],
                        'type' => 'object',
                    ],
                ],
                '$schema' => 'https://json-schema.org/draft/2020-12/schema',
                'additionalProperties' => false,
                'properties' => [
                    'forceRedactedBadge' => [
                        'type' => 'boolean',
                    ],
                    'items' => [
                        'items' => [
                            '$ref' => '#/$defs/FilesSummaryRefDto',
                        ],
                        'type' => 'array',
                    ],
                ],
                'required' => [
                    'items',
                ],
                'type' => 'object',
            ],
            'output_schema' => [
                '$defs' => [
                    'FilesSummaryItemOutputDto' => [
                        'additionalProperties' => false,
                        'properties' => [
                            'aclVersion' => [
                                'type' => 'integer',
                            ],
                            'id' => [
                                'type' => 'string',
                            ],
                            'redactedBadge' => [
                                'type' => 'boolean',
                            ],
                            'statusBadge' => [
                                'type' => [
                                    'string',
                                    'null',
                                ],
                            ],
                            'subtitle' => [
                                'type' => [
                                    'string',
                                    'null',
                                ],
                            ],
                            'title' => [
                                'type' => 'string',
                            ],
                            'type' => [
                                'type' => 'string',
                            ],
                            'updatedAtIso' => [
                                'type' => 'string',
                            ],
                        ],
                        'required' => [
                            'type',
                            'id',
                            'title',
                            'updatedAtIso',
                            'aclVersion',
                            'redactedBadge',
                        ],
                        'type' => 'object',
                    ],
                ],
                '$schema' => 'https://json-schema.org/draft/2020-12/schema',
                'additionalProperties' => false,
                'properties' => [
                    'items' => [
                        'items' => [
                            '$ref' => '#/$defs/FilesSummaryItemOutputDto',
                        ],
                        'type' => 'array',
                    ],
                ],
                'required' => [
                    'items',
                ],
                'type' => 'object',
            ],
            'contract_hash' => 'jcs-sha256-v1:601637c356992b8013eb1a444a8421aabdc7c9bd3f8ee42329736fbaa2affc36',
        ],
        'files.entities.resolve_access_batch' => [
            'operation_id' => 'files.entities.resolve_access_batch',
            'module_slug' => 'document_vault',
            'handler_class' => 'FlexCrm\\Modules\\DocumentVault\\Application\\Queries\\ResolveFilesAccessBatchQuery',
            'input_class' => 'FlexCrm\\Modules\\DocumentVault\\Application\\Queries\\ResolveFilesAccessBatchInput',
            'output_class' => 'FlexCrm\\Modules\\DocumentVault\\Application\\Queries\\ResolveFilesAccessBatchOutput',
            'mutation' => false,
            'idempotency_policy' => 'none',
            'hitl_policy' => 'none',
            'transactional' => true,
            'default_timeout_ms' => 5000,
            'summary' => 'Resolve access of 1..100 Files entities (anti-oracle, WireDeadlineBudget >= 201ms/151ms).',
            'rest' => null,
            'wire' => [
                'method' => 'POST',
                'path' => '/internal/v1/files/entities/resolve-access-batch',
                'allowedCallers' => [
                    'ai',
                    'crm',
                    'feed',
                    'messenger',
                ],
                'mutation' => false,
                'minCallerBudgetMs' => 201,
                'minReceiverBudgetMs' => 151,
            ],
            'mcp' => null,
            'entitlements' => [
                [
                    'appSlot' => 'plan:base',
                    'featureKey' => null,
                    'minRemaining' => 1,
                    'quotaKey' => null,
                    'requiresUserSeat' => false,
                ],
            ],
            'permissions' => [
                [
                    'entityType' => null,
                    'permissionKey' => 'wire.entities.resolve_access',
                    'resourceParam' => null,
                ],
            ],
            'input_schema' => [
                '$defs' => [
                    'FilesEntityRefItemDto' => [
                        'additionalProperties' => false,
                        'properties' => [
                            'id' => [
                                'type' => 'string',
                            ],
                            'minAclVersion' => [
                                'type' => [
                                    'integer',
                                    'null',
                                ],
                            ],
                            'type' => [
                                'type' => 'string',
                            ],
                        ],
                        'required' => [
                            'type',
                            'id',
                        ],
                        'type' => 'object',
                    ],
                ],
                '$schema' => 'https://json-schema.org/draft/2020-12/schema',
                'additionalProperties' => false,
                'properties' => [
                    'items' => [
                        'items' => [
                            '$ref' => '#/$defs/FilesEntityRefItemDto',
                        ],
                        'type' => 'array',
                    ],
                    'purpose' => [
                        'type' => 'string',
                    ],
                ],
                'required' => [
                    'items',
                ],
                'type' => 'object',
            ],
            'output_schema' => [
                '$defs' => [
                    'FilesEntityAccessDecisionDto' => [
                        'additionalProperties' => false,
                        'properties' => [
                            'aclVersion' => [
                                'type' => [
                                    'integer',
                                    'null',
                                ],
                            ],
                            'allowedActions' => [
                                'items' => [
                                    'type' => 'string',
                                ],
                                'type' => 'array',
                            ],
                            'id' => [
                                'type' => 'string',
                            ],
                            'lifecycleState' => [
                                'type' => [
                                    'string',
                                    'null',
                                ],
                            ],
                            'principalGroupUrn' => [
                                'type' => [
                                    'string',
                                    'null',
                                ],
                            ],
                            'type' => [
                                'type' => 'string',
                            ],
                            'visible' => [
                                'type' => 'boolean',
                            ],
                        ],
                        'required' => [
                            'type',
                            'id',
                            'visible',
                            'allowedActions',
                        ],
                        'type' => 'object',
                    ],
                ],
                '$schema' => 'https://json-schema.org/draft/2020-12/schema',
                'additionalProperties' => false,
                'properties' => [
                    'results' => [
                        'items' => [
                            '$ref' => '#/$defs/FilesEntityAccessDecisionDto',
                        ],
                        'type' => 'array',
                    ],
                ],
                'required' => [
                    'results',
                ],
                'type' => 'object',
            ],
            'contract_hash' => 'jcs-sha256-v1:a93402e38b4046962468bfcf9de1c6556c36a2eb934aa52767a0bb64a9ecfd7a',
        ],
        'files.folders.create' => [
            'operation_id' => 'files.folders.create',
            'module_slug' => 'document_vault',
            'handler_class' => 'FlexCrm\\Modules\\DocumentVault\\Application\\Actions\\CreateFolderAction',
            'input_class' => 'FlexCrm\\Modules\\DocumentVault\\Application\\Actions\\CreateFolderInput',
            'output_class' => 'FlexCrm\\Modules\\DocumentVault\\Application\\Actions\\CreateFolderOutput',
            'mutation' => true,
            'idempotency_policy' => 'required_jcs_24h',
            'hitl_policy' => 'optional_elicitation',
            'transactional' => true,
            'default_timeout_ms' => 5000,
            'summary' => 'Create a folder inside an authorized DocumentVault drive.',
            'rest' => [
                'method' => 'POST',
                'path' => '/api/v1/files/folders',
                'version' => 'v1',
                'successStatus' => 201,
                'middleware' => [],
            ],
            'wire' => [
                'method' => 'POST',
                'path' => '/internal/v1/files/folders/create',
                'allowedCallers' => [
                    'ai',
                    'crm',
                    'files',
                ],
                'mutation' => true,
                'minCallerBudgetMs' => 201,
                'minReceiverBudgetMs' => 151,
            ],
            'mcp' => [
                'name' => 'files_create_folder',
                'description' => 'Create a folder in an authorized DocumentVault destination.',
                'readOnlyHint' => false,
                'destructiveHint' => false,
                'idempotentHint' => true,
                'openWorldHint' => false,
                'pinnedDiscovery' => false,
            ],
            'entitlements' => [
                [
                    'appSlot' => 'plan:base',
                    'featureKey' => 'files.core.enabled',
                    'minRemaining' => 1,
                    'quotaKey' => null,
                    'requiresUserSeat' => false,
                ],
            ],
            'permissions' => [
                [
                    'entityType' => null,
                    'permissionKey' => 'files.node.create',
                    'resourceParam' => null,
                ],
            ],
            'input_schema' => [
                '$schema' => 'https://json-schema.org/draft/2020-12/schema',
                'additionalProperties' => false,
                'properties' => [
                    'driveId' => [
                        'type' => 'string',
                    ],
                    'name' => [
                        'type' => 'string',
                    ],
                    'parentId' => [
                        'type' => [
                            'string',
                            'null',
                        ],
                    ],
                ],
                'required' => [
                    'driveId',
                    'name',
                ],
                'type' => 'object',
            ],
            'output_schema' => [
                '$schema' => 'https://json-schema.org/draft/2020-12/schema',
                'additionalProperties' => false,
                'properties' => [
                    'driveId' => [
                        'type' => 'string',
                    ],
                    'name' => [
                        'type' => 'string',
                    ],
                    'nodeId' => [
                        'type' => 'string',
                    ],
                    'outboxEvent' => [
                        'type' => 'string',
                    ],
                    'parentId' => [
                        'type' => [
                            'string',
                            'null',
                        ],
                    ],
                ],
                'required' => [
                    'nodeId',
                    'driveId',
                    'name',
                    'outboxEvent',
                ],
                'type' => 'object',
            ],
            'contract_hash' => 'jcs-sha256-v1:84798275c83b5757888b3d55ed986b1cd86fabf691a647d26cfb90161210fb1f',
        ],
        'files.folders.list' => [
            'operation_id' => 'files.folders.list',
            'module_slug' => 'document_vault',
            'handler_class' => 'FlexCrm\\Modules\\DocumentVault\\Application\\Queries\\ListFolderQuery',
            'input_class' => 'FlexCrm\\Modules\\DocumentVault\\Application\\Queries\\ListFolderInput',
            'output_class' => 'FlexCrm\\Modules\\DocumentVault\\Application\\Queries\\ListFolderOutput',
            'mutation' => false,
            'idempotency_policy' => 'none',
            'hitl_policy' => 'none',
            'transactional' => true,
            'default_timeout_ms' => 5000,
            'summary' => 'List up to 100 visible entries inside a DocumentVault folder (RLS + ACL filtered).',
            'rest' => [
                'method' => 'GET',
                'path' => '/api/v1/files/folders/{folderId}/nodes',
                'version' => 'v1',
                'successStatus' => 200,
                'middleware' => [],
            ],
            'wire' => [
                'method' => 'POST',
                'path' => '/internal/v1/files/folders/list',
                'allowedCallers' => [
                    'ai',
                    'crm',
                    'files',
                ],
                'mutation' => false,
                'minCallerBudgetMs' => 201,
                'minReceiverBudgetMs' => 151,
            ],
            'mcp' => [
                'name' => 'files_list_folder',
                'description' => 'List children of an authorized folder (up to 100 entries, RLS and ACL filtered).',
                'readOnlyHint' => true,
                'destructiveHint' => false,
                'idempotentHint' => false,
                'openWorldHint' => false,
                'pinnedDiscovery' => false,
            ],
            'entitlements' => [
                [
                    'appSlot' => 'plan:base',
                    'featureKey' => 'files.core.enabled',
                    'minRemaining' => 1,
                    'quotaKey' => null,
                    'requiresUserSeat' => false,
                ],
            ],
            'permissions' => [
                [
                    'entityType' => null,
                    'permissionKey' => 'files.node.view',
                    'resourceParam' => null,
                ],
            ],
            'input_schema' => [
                '$schema' => 'https://json-schema.org/draft/2020-12/schema',
                'additionalProperties' => false,
                'properties' => [
                    'after' => [
                        'type' => [
                            'string',
                            'null',
                        ],
                    ],
                    'driveId' => [
                        'type' => 'string',
                    ],
                    'folderId' => [
                        'type' => [
                            'string',
                            'null',
                        ],
                    ],
                    'limit' => [
                        'type' => 'integer',
                    ],
                ],
                'required' => [
                    'driveId',
                ],
                'type' => 'object',
            ],
            'output_schema' => [
                '$defs' => [
                    'FolderChildDto' => [
                        'additionalProperties' => false,
                        'properties' => [
                            'byteSize' => [
                                'type' => [
                                    'integer',
                                    'null',
                                ],
                            ],
                            'kind' => [
                                'type' => 'string',
                            ],
                            'mimeType' => [
                                'type' => [
                                    'string',
                                    'null',
                                ],
                            ],
                            'name' => [
                                'type' => 'string',
                            ],
                            'nodeId' => [
                                'type' => 'string',
                            ],
                        ],
                        'required' => [
                            'nodeId',
                            'name',
                            'kind',
                        ],
                        'type' => 'object',
                    ],
                ],
                '$schema' => 'https://json-schema.org/draft/2020-12/schema',
                'additionalProperties' => false,
                'properties' => [
                    'items' => [
                        'items' => [
                            '$ref' => '#/$defs/FolderChildDto',
                        ],
                        'type' => 'array',
                    ],
                    'nextCursor' => [
                        'type' => [
                            'string',
                            'null',
                        ],
                    ],
                ],
                'required' => [
                    'items',
                ],
                'type' => 'object',
            ],
            'contract_hash' => 'jcs-sha256-v1:03827adde4ebe02c9953500f249077f0a0ed2dccfa6f47a7d4c2d7180c3156a2',
        ],
        'files.legal_hold.place' => [
            'operation_id' => 'files.legal_hold.place',
            'module_slug' => 'document_vault',
            'handler_class' => 'FlexCrm\\Modules\\DocumentVault\\Application\\Actions\\PlaceLegalHoldAction',
            'input_class' => 'FlexCrm\\Modules\\DocumentVault\\Application\\Actions\\PlaceLegalHoldInput',
            'output_class' => 'FlexCrm\\Modules\\DocumentVault\\Application\\Actions\\PlaceLegalHoldOutput',
            'mutation' => true,
            'idempotency_policy' => 'required_jcs_7d',
            'hitl_policy' => 'required_confirmation_gate',
            'transactional' => true,
            'default_timeout_ms' => 5000,
            'summary' => 'Place a statutory 402-FZ or litigation legal hold with mandatory HITL confirmation.',
            'rest' => [
                'method' => 'POST',
                'path' => '/api/v1/files/legal-holds',
                'version' => 'v1',
                'successStatus' => 200,
                'middleware' => [],
            ],
            'wire' => [
                'method' => 'POST',
                'path' => '/internal/v1/files/legal-holds/place',
                'allowedCallers' => [
                    'ai',
                    'central',
                    'crm',
                    'files',
                ],
                'mutation' => true,
                'minCallerBudgetMs' => 201,
                'minReceiverBudgetMs' => 151,
            ],
            'mcp' => [
                'name' => 'files_place_legal_hold',
                'description' => 'Place a statutory 402-FZ or litigation legal hold on a node, folder subtree, or entity drive.',
                'readOnlyHint' => false,
                'destructiveHint' => true,
                'idempotentHint' => true,
                'openWorldHint' => false,
                'pinnedDiscovery' => false,
            ],
            'entitlements' => [
                [
                    'appSlot' => 'plan:base',
                    'featureKey' => 'compliance.legal_hold.enabled',
                    'minRemaining' => 1,
                    'quotaKey' => null,
                    'requiresUserSeat' => false,
                ],
            ],
            'permissions' => [
                [
                    'entityType' => null,
                    'permissionKey' => 'files.legal_hold.place',
                    'resourceParam' => null,
                ],
            ],
            'input_schema' => [
                '$schema' => 'https://json-schema.org/draft/2020-12/schema',
                'additionalProperties' => false,
                'properties' => [
                    'confirmationToken' => [
                        'type' => [
                            'string',
                            'null',
                        ],
                    ],
                    'externalRef' => [
                        'type' => [
                            'string',
                            'null',
                        ],
                    ],
                    'holdCategory' => [
                        'type' => 'string',
                    ],
                    'isPledgeContract' => [
                        'type' => 'boolean',
                    ],
                    'legalBasisCode' => [
                        'type' => 'string',
                    ],
                    'reason' => [
                        'type' => 'string',
                    ],
                    'retainUntilIso' => [
                        'type' => [
                            'string',
                            'null',
                        ],
                    ],
                    'retentionYears' => [
                        'type' => [
                            'integer',
                            'null',
                        ],
                    ],
                    'scopeId' => [
                        'type' => 'string',
                    ],
                    'scopeType' => [
                        'type' => 'string',
                    ],
                ],
                'required' => [
                    'scopeType',
                    'scopeId',
                    'holdCategory',
                    'legalBasisCode',
                    'reason',
                ],
                'type' => 'object',
            ],
            'output_schema' => [
                '$schema' => 'https://json-schema.org/draft/2020-12/schema',
                'additionalProperties' => false,
                'properties' => [
                    'holdCategory' => [
                        'type' => 'string',
                    ],
                    'jcsDigest' => [
                        'type' => 'string',
                    ],
                    'legalHoldId' => [
                        'type' => 'string',
                    ],
                    'outboxEvent' => [
                        'type' => 'string',
                    ],
                    'retainUntilIso' => [
                        'type' => [
                            'string',
                            'null',
                        ],
                    ],
                    'status' => [
                        'type' => 'string',
                    ],
                ],
                'required' => [
                    'legalHoldId',
                    'status',
                    'holdCategory',
                    'jcsDigest',
                    'outboxEvent',
                ],
                'type' => 'object',
            ],
            'contract_hash' => 'jcs-sha256-v1:5f1a0c9e7d1c5b30c45dacf242487e71609196f16727f6ecf5886404d904d3fa',
        ],
        'files.legal_hold.release' => [
            'operation_id' => 'files.legal_hold.release',
            'module_slug' => 'document_vault',
            'handler_class' => 'FlexCrm\\Modules\\DocumentVault\\Application\\Actions\\ReleaseLegalHoldAction',
            'input_class' => 'FlexCrm\\Modules\\DocumentVault\\Application\\Actions\\ReleaseLegalHoldInput',
            'output_class' => 'FlexCrm\\Modules\\DocumentVault\\Application\\Actions\\ReleaseLegalHoldOutput',
            'mutation' => true,
            'idempotency_policy' => 'required_jcs_24h',
            'hitl_policy' => 'required_confirmation_gate',
            'transactional' => true,
            'default_timeout_ms' => 5000,
            'summary' => 'Release an active legal hold with 4-eyes SoD and HITL confirmation.',
            'rest' => [
                'method' => 'POST',
                'path' => '/api/v1/files/legal-holds/{holdId}/release',
                'version' => 'v1',
                'successStatus' => 200,
                'middleware' => [],
            ],
            'wire' => [
                'method' => 'POST',
                'path' => '/internal/v1/files/legal-holds/release',
                'allowedCallers' => [
                    'ai',
                    'central',
                    'crm',
                ],
                'mutation' => true,
                'minCallerBudgetMs' => 201,
                'minReceiverBudgetMs' => 151,
            ],
            'mcp' => [
                'name' => 'files_release_legal_hold',
                'description' => 'Release an active legal hold with mandatory 4-eyes separation of duties and HITL confirmation.',
                'readOnlyHint' => false,
                'destructiveHint' => true,
                'idempotentHint' => true,
                'openWorldHint' => false,
                'pinnedDiscovery' => false,
            ],
            'entitlements' => [
                [
                    'appSlot' => 'plan:base',
                    'featureKey' => 'compliance.legal_hold.enabled',
                    'minRemaining' => 1,
                    'quotaKey' => null,
                    'requiresUserSeat' => false,
                ],
            ],
            'permissions' => [
                [
                    'entityType' => null,
                    'permissionKey' => 'files.legal_hold.release',
                    'resourceParam' => null,
                ],
            ],
            'input_schema' => [
                '$schema' => 'https://json-schema.org/draft/2020-12/schema',
                'additionalProperties' => false,
                'properties' => [
                    'confirmationToken' => [
                        'type' => [
                            'string',
                            'null',
                        ],
                    ],
                    'dualControlApproverId' => [
                        'type' => 'string',
                    ],
                    'holdId' => [
                        'type' => 'string',
                    ],
                    'releaseReason' => [
                        'type' => 'string',
                    ],
                ],
                'required' => [
                    'holdId',
                    'dualControlApproverId',
                    'releaseReason',
                ],
                'type' => 'object',
            ],
            'output_schema' => [
                '$schema' => 'https://json-schema.org/draft/2020-12/schema',
                'additionalProperties' => false,
                'properties' => [
                    'jcsDigest' => [
                        'type' => 'string',
                    ],
                    'legalHoldId' => [
                        'type' => 'string',
                    ],
                    'outboxEvent' => [
                        'type' => 'string',
                    ],
                    'releasedAtIso' => [
                        'type' => 'string',
                    ],
                    'status' => [
                        'type' => 'string',
                    ],
                ],
                'required' => [
                    'legalHoldId',
                    'status',
                    'releasedAtIso',
                    'jcsDigest',
                    'outboxEvent',
                ],
                'type' => 'object',
            ],
            'contract_hash' => 'jcs-sha256-v1:2bb16290f67fc7ddbbbf31950faa41f62069ed6b678b24d12fc7124aa1a26981',
        ],
        'files.nodes.copy_to_entity_drive' => [
            'operation_id' => 'files.nodes.copy_to_entity_drive',
            'module_slug' => 'document_vault',
            'handler_class' => 'FlexCrm\\Modules\\DocumentVault\\Application\\Actions\\CopyNodeToEntityDriveAction',
            'input_class' => 'FlexCrm\\Modules\\DocumentVault\\Application\\Actions\\CopyNodeToEntityDriveInput',
            'output_class' => 'FlexCrm\\Modules\\DocumentVault\\Application\\Actions\\CopyNodeToEntityDriveOutput',
            'mutation' => true,
            'idempotency_policy' => 'required_jcs_24h',
            'hitl_policy' => 'none',
            'transactional' => true,
            'default_timeout_ms' => 5000,
            'summary' => 'Copy a readable Vault node into an EntityDrive via CoW blob_id reference (0 S3 copy).',
            'rest' => [
                'method' => 'POST',
                'path' => '/api/v1/files/nodes/{nodeId}/copy-to-entity-drive',
                'version' => 'v1',
                'successStatus' => 200,
                'middleware' => [],
            ],
            'wire' => [
                'method' => 'POST',
                'path' => '/internal/v1/files/nodes/copy-to-entity-drive',
                'allowedCallers' => [
                    'ai',
                    'crm',
                    'feed',
                    'files',
                    'messenger',
                ],
                'mutation' => true,
                'minCallerBudgetMs' => 201,
                'minReceiverBudgetMs' => 151,
            ],
            'mcp' => null,
            'entitlements' => [
                [
                    'appSlot' => 'plan:base',
                    'featureKey' => null,
                    'minRemaining' => 1,
                    'quotaKey' => null,
                    'requiresUserSeat' => false,
                ],
            ],
            'permissions' => [
                [
                    'entityType' => null,
                    'permissionKey' => 'files.node.create',
                    'resourceParam' => null,
                ],
            ],
            'input_schema' => [
                '$schema' => 'https://json-schema.org/draft/2020-12/schema',
                'additionalProperties' => false,
                'properties' => [
                    'newName' => [
                        'type' => [
                            'string',
                            'null',
                        ],
                    ],
                    'nodeId' => [
                        'type' => 'string',
                    ],
                    'quotaRemainingBytes' => [
                        'type' => [
                            'integer',
                            'null',
                        ],
                    ],
                    'targetDriveId' => [
                        'type' => 'string',
                    ],
                    'targetParentId' => [
                        'type' => [
                            'string',
                            'null',
                        ],
                    ],
                ],
                'required' => [
                    'nodeId',
                    'targetDriveId',
                ],
                'type' => 'object',
            ],
            'output_schema' => [
                '$schema' => 'https://json-schema.org/draft/2020-12/schema',
                'additionalProperties' => false,
                'properties' => [
                    'blobId' => [
                        'type' => 'string',
                    ],
                    'nodeId' => [
                        'type' => 'string',
                    ],
                    'outboxEvent' => [
                        'type' => 'string',
                    ],
                    's3CopiesPerformed' => [
                        'type' => 'integer',
                    ],
                    'targetDriveId' => [
                        'type' => 'string',
                    ],
                ],
                'required' => [
                    'nodeId',
                    'targetDriveId',
                    'blobId',
                    's3CopiesPerformed',
                    'outboxEvent',
                ],
                'type' => 'object',
            ],
            'contract_hash' => 'jcs-sha256-v1:ce8b4c872f00548a6cebc27820ef6e24425e6baf33f8755afab9fee3077e157d',
        ],
        'files.nodes.create_collab_document' => [
            'operation_id' => 'files.nodes.create_collab_document',
            'module_slug' => 'collab',
            'handler_class' => 'FlexCrm\\Modules\\Collab\\Application\\Actions\\CreateCollabDocumentAction',
            'input_class' => 'FlexCrm\\Modules\\Collab\\Application\\Actions\\CreateCollabDocumentInput',
            'output_class' => 'FlexCrm\\Modules\\Collab\\Application\\Actions\\CreateCollabDocumentOutput',
            'mutation' => true,
            'idempotency_policy' => 'required_jcs_24h',
            'hitl_policy' => 'none',
            'transactional' => true,
            'default_timeout_ms' => 5000,
            'summary' => 'Create a collaborative Hocuspocus document node with create-only collab_rooms seeding.',
            'rest' => [
                'method' => 'POST',
                'path' => '/api/v1/collab/documents',
                'version' => 'v1',
                'successStatus' => 201,
                'middleware' => [],
            ],
            'wire' => [
                'method' => 'POST',
                'path' => '/internal/v1/files/nodes/create-collab-document',
                'allowedCallers' => [
                    'ai',
                    'crm',
                    'files',
                ],
                'mutation' => true,
                'minCallerBudgetMs' => 201,
                'minReceiverBudgetMs' => 151,
            ],
            'mcp' => null,
            'entitlements' => [
                [
                    'appSlot' => 'addon:collab',
                    'featureKey' => 'collab.core.enabled',
                    'minRemaining' => 1,
                    'quotaKey' => null,
                    'requiresUserSeat' => false,
                ],
            ],
            'permissions' => [
                [
                    'entityType' => null,
                    'permissionKey' => 'collab.document.create',
                    'resourceParam' => null,
                ],
            ],
            'input_schema' => [
                '$schema' => 'https://json-schema.org/draft/2020-12/schema',
                'additionalProperties' => false,
                'properties' => [
                    'driveId' => [
                        'type' => 'string',
                    ],
                    'name' => [
                        'type' => 'string',
                    ],
                    'nodeId' => [
                        'type' => [
                            'string',
                            'null',
                        ],
                    ],
                    'parentId' => [
                        'type' => [
                            'string',
                            'null',
                        ],
                    ],
                    'roomName' => [
                        'type' => [
                            'string',
                            'null',
                        ],
                    ],
                ],
                'required' => [
                    'driveId',
                    'name',
                ],
                'type' => 'object',
            ],
            'output_schema' => [
                '$schema' => 'https://json-schema.org/draft/2020-12/schema',
                'additionalProperties' => false,
                'properties' => [
                    'driveId' => [
                        'type' => 'string',
                    ],
                    'jcsDigest' => [
                        'type' => 'string',
                    ],
                    'nodeId' => [
                        'type' => 'string',
                    ],
                    'outboxEvent' => [
                        'type' => 'string',
                    ],
                    'roomGeneration' => [
                        'type' => 'integer',
                    ],
                    'roomName' => [
                        'type' => 'string',
                    ],
                ],
                'required' => [
                    'nodeId',
                    'driveId',
                    'roomName',
                    'roomGeneration',
                    'jcsDigest',
                    'outboxEvent',
                ],
                'type' => 'object',
            ],
            'contract_hash' => 'jcs-sha256-v1:e709571370ba161ebb73f0c17bf1b687df2a5c7e17476ebd2685cc4a5841bd63',
        ],
        'files.nodes.create_univer_sheet' => [
            'operation_id' => 'files.nodes.create_univer_sheet',
            'module_slug' => 'spreadsheets',
            'handler_class' => 'FlexCrm\\Modules\\Spreadsheets\\Application\\Actions\\CreateUniverSheetAction',
            'input_class' => 'FlexCrm\\Modules\\Spreadsheets\\Application\\Actions\\CreateUniverSheetInput',
            'output_class' => 'FlexCrm\\Modules\\Spreadsheets\\Application\\Actions\\CreateUniverSheetOutput',
            'mutation' => true,
            'idempotency_policy' => 'required_jcs_24h',
            'hitl_policy' => 'none',
            'transactional' => true,
            'default_timeout_ms' => 5000,
            'summary' => 'Create a Univer spreadsheet workbook node with unitId.',
            'rest' => [
                'method' => 'POST',
                'path' => '/api/v1/sheets/workbooks',
                'version' => 'v1',
                'successStatus' => 201,
                'middleware' => [],
            ],
            'wire' => [
                'method' => 'POST',
                'path' => '/internal/v1/files/nodes/create-univer-sheet',
                'allowedCallers' => [
                    'ai',
                    'crm',
                    'files',
                ],
                'mutation' => true,
                'minCallerBudgetMs' => 201,
                'minReceiverBudgetMs' => 151,
            ],
            'mcp' => null,
            'entitlements' => [
                [
                    'appSlot' => 'addon:sheets',
                    'featureKey' => 'sheets.core.enabled',
                    'minRemaining' => 1,
                    'quotaKey' => null,
                    'requiresUserSeat' => false,
                ],
            ],
            'permissions' => [
                [
                    'entityType' => null,
                    'permissionKey' => 'sheets.workbook.create',
                    'resourceParam' => null,
                ],
            ],
            'input_schema' => [
                '$schema' => 'https://json-schema.org/draft/2020-12/schema',
                'additionalProperties' => false,
                'properties' => [
                    'driveId' => [
                        'type' => 'string',
                    ],
                    'name' => [
                        'type' => 'string',
                    ],
                    'parentId' => [
                        'type' => [
                            'string',
                            'null',
                        ],
                    ],
                    'unitId' => [
                        'type' => [
                            'string',
                            'null',
                        ],
                    ],
                ],
                'required' => [
                    'driveId',
                    'name',
                ],
                'type' => 'object',
            ],
            'output_schema' => [
                '$schema' => 'https://json-schema.org/draft/2020-12/schema',
                'additionalProperties' => false,
                'properties' => [
                    'jcsDigest' => [
                        'type' => 'string',
                    ],
                    'loadMethod' => [
                        'type' => 'string',
                    ],
                    'nodeId' => [
                        'type' => 'string',
                    ],
                    'outboxEvents' => [
                        'items' => [
                            'type' => 'string',
                        ],
                        'type' => 'array',
                    ],
                    'unitId' => [
                        'type' => 'string',
                    ],
                ],
                'required' => [
                    'nodeId',
                    'unitId',
                    'loadMethod',
                    'jcsDigest',
                    'outboxEvents',
                ],
                'type' => 'object',
            ],
            'contract_hash' => 'jcs-sha256-v1:44df4aa7ba6621b2d08308c513849fea00a219748ab263ccd4df6d38e1d8e2a4',
        ],
        'files.nodes.detach_pointers' => [
            'operation_id' => 'files.nodes.detach_pointers',
            'module_slug' => 'document_vault',
            'handler_class' => 'FlexCrm\\Modules\\DocumentVault\\Application\\Actions\\DetachNodePointersAction',
            'input_class' => 'FlexCrm\\Modules\\DocumentVault\\Application\\Actions\\DetachNodePointersInput',
            'output_class' => 'FlexCrm\\Modules\\DocumentVault\\Application\\Actions\\DetachNodePointersOutput',
            'mutation' => true,
            'idempotency_policy' => 'required_jcs_24h',
            'hitl_policy' => 'none',
            'transactional' => true,
            'default_timeout_ms' => 5000,
            'summary' => 'Detach cell-owned blob pointers with caller cell verification and LegalHold enforcement.',
            'rest' => null,
            'wire' => [
                'method' => 'POST',
                'path' => '/internal/v1/files/nodes/detach-pointers',
                'allowedCallers' => [
                    'crm',
                    'feed',
                    'messenger',
                ],
                'mutation' => true,
                'minCallerBudgetMs' => 201,
                'minReceiverBudgetMs' => 151,
            ],
            'mcp' => null,
            'entitlements' => [
                [
                    'appSlot' => 'plan:base',
                    'featureKey' => null,
                    'minRemaining' => 1,
                    'quotaKey' => null,
                    'requiresUserSeat' => false,
                ],
            ],
            'permissions' => [
                [
                    'entityType' => null,
                    'permissionKey' => 'wire.files.detach_pointers',
                    'resourceParam' => null,
                ],
            ],
            'input_schema' => [
                '$schema' => 'https://json-schema.org/draft/2020-12/schema',
                'additionalProperties' => false,
                'properties' => [
                    'ownerCell' => [
                        'type' => 'string',
                    ],
                    'ownerEntityId' => [
                        'type' => 'string',
                    ],
                    'pointerIds' => [
                        'items' => [
                            'type' => 'string',
                        ],
                        'type' => 'array',
                    ],
                ],
                'required' => [
                    'ownerCell',
                    'ownerEntityId',
                    'pointerIds',
                ],
                'type' => 'object',
            ],
            'output_schema' => [
                '$schema' => 'https://json-schema.org/draft/2020-12/schema',
                'additionalProperties' => false,
                'properties' => [
                    'detachedPointerIds' => [
                        'items' => [
                            'type' => 'string',
                        ],
                        'type' => 'array',
                    ],
                    'outboxEvent' => [
                        'type' => 'string',
                    ],
                ],
                'required' => [
                    'detachedPointerIds',
                    'outboxEvent',
                ],
                'type' => 'object',
            ],
            'contract_hash' => 'jcs-sha256-v1:e49772a6ff9c63956fab411aa0963bb94c8872ba5c7184145b4e67c7e227d5b8',
        ],
        'files.nodes.get_meta' => [
            'operation_id' => 'files.nodes.get_meta',
            'module_slug' => 'document_vault',
            'handler_class' => 'FlexCrm\\Modules\\DocumentVault\\Application\\Queries\\GetNodeMetaQuery',
            'input_class' => 'FlexCrm\\Modules\\DocumentVault\\Application\\Queries\\GetNodeMetaInput',
            'output_class' => 'FlexCrm\\Modules\\DocumentVault\\Application\\Queries\\GetNodeMetaOutput',
            'mutation' => false,
            'idempotency_policy' => 'none',
            'hitl_policy' => 'none',
            'transactional' => true,
            'default_timeout_ms' => 5000,
            'summary' => 'Read metadata, SHA-256, and LegalHold status of one visible Vault node (0 S3 I/O).',
            'rest' => [
                'method' => 'GET',
                'path' => '/api/v1/files/nodes/{nodeId}',
                'version' => 'v1',
                'successStatus' => 200,
                'middleware' => [],
            ],
            'wire' => [
                'method' => 'POST',
                'path' => '/internal/v1/files/nodes/get-meta',
                'allowedCallers' => [
                    'ai',
                    'crm',
                    'files',
                ],
                'mutation' => false,
                'minCallerBudgetMs' => 201,
                'minReceiverBudgetMs' => 151,
            ],
            'mcp' => [
                'name' => 'files_get_node_meta',
                'description' => 'Read metadata, SHA-256 digest, and active LegalHold status for a visible Vault node.',
                'readOnlyHint' => true,
                'destructiveHint' => false,
                'idempotentHint' => false,
                'openWorldHint' => false,
                'pinnedDiscovery' => false,
            ],
            'entitlements' => [
                [
                    'appSlot' => 'plan:base',
                    'featureKey' => 'files.core.enabled',
                    'minRemaining' => 1,
                    'quotaKey' => null,
                    'requiresUserSeat' => false,
                ],
            ],
            'permissions' => [
                [
                    'entityType' => null,
                    'permissionKey' => 'files.node.view',
                    'resourceParam' => null,
                ],
            ],
            'input_schema' => [
                '$schema' => 'https://json-schema.org/draft/2020-12/schema',
                'additionalProperties' => false,
                'properties' => [
                    'nodeId' => [
                        'type' => 'string',
                    ],
                ],
                'required' => [
                    'nodeId',
                ],
                'type' => 'object',
            ],
            'output_schema' => [
                '$schema' => 'https://json-schema.org/draft/2020-12/schema',
                'additionalProperties' => false,
                'properties' => [
                    'byteSize' => [
                        'type' => [
                            'integer',
                            'null',
                        ],
                    ],
                    'driveId' => [
                        'type' => 'string',
                    ],
                    'kind' => [
                        'type' => 'string',
                    ],
                    'legalHoldActive' => [
                        'type' => 'boolean',
                    ],
                    'mimeType' => [
                        'type' => [
                            'string',
                            'null',
                        ],
                    ],
                    'name' => [
                        'type' => 'string',
                    ],
                    'nodeId' => [
                        'type' => 'string',
                    ],
                    'sha256' => [
                        'type' => [
                            'string',
                            'null',
                        ],
                    ],
                ],
                'required' => [
                    'nodeId',
                    'driveId',
                    'name',
                    'kind',
                    'legalHoldActive',
                ],
                'type' => 'object',
            ],
            'contract_hash' => 'jcs-sha256-v1:a7a6dcfa245677659651fd12811666cba36aad5088747139566af8b0055bc88e',
        ],
        'files.nodes.get_meta_batch' => [
            'operation_id' => 'files.nodes.get_meta_batch',
            'module_slug' => 'document_vault',
            'handler_class' => 'FlexCrm\\Modules\\DocumentVault\\Application\\Queries\\GetNodeMetaBatchQuery',
            'input_class' => 'FlexCrm\\Modules\\DocumentVault\\Application\\Queries\\GetNodeMetaBatchInput',
            'output_class' => 'FlexCrm\\Modules\\DocumentVault\\Application\\Queries\\GetNodeMetaBatchOutput',
            'mutation' => false,
            'idempotency_policy' => 'none',
            'hitl_policy' => 'none',
            'transactional' => true,
            'default_timeout_ms' => 5000,
            'summary' => 'Batch read metadata for 1..100 Vault nodes filtered by ACL and RLS (0 S3 I/O).',
            'rest' => null,
            'wire' => [
                'method' => 'POST',
                'path' => '/internal/v1/files/nodes/get-meta-batch',
                'allowedCallers' => [
                    'ai',
                    'crm',
                    'feed',
                    'messenger',
                ],
                'mutation' => false,
                'minCallerBudgetMs' => 201,
                'minReceiverBudgetMs' => 151,
            ],
            'mcp' => null,
            'entitlements' => [
                [
                    'appSlot' => 'plan:base',
                    'featureKey' => null,
                    'minRemaining' => 1,
                    'quotaKey' => null,
                    'requiresUserSeat' => false,
                ],
            ],
            'permissions' => [
                [
                    'entityType' => null,
                    'permissionKey' => 'wire.files.read_meta',
                    'resourceParam' => null,
                ],
            ],
            'input_schema' => [
                '$schema' => 'https://json-schema.org/draft/2020-12/schema',
                'additionalProperties' => false,
                'properties' => [
                    'nodeIds' => [
                        'items' => [
                            'type' => 'string',
                        ],
                        'type' => 'array',
                    ],
                ],
                'required' => [
                    'nodeIds',
                ],
                'type' => 'object',
            ],
            'output_schema' => [
                '$defs' => [
                    'BatchNodeMetaDto' => [
                        'additionalProperties' => false,
                        'properties' => [
                            'byteSize' => [
                                'type' => [
                                    'integer',
                                    'null',
                                ],
                            ],
                            'driveId' => [
                                'type' => 'string',
                            ],
                            'kind' => [
                                'type' => 'string',
                            ],
                            'mimeType' => [
                                'type' => [
                                    'string',
                                    'null',
                                ],
                            ],
                            'name' => [
                                'type' => 'string',
                            ],
                            'nodeId' => [
                                'type' => 'string',
                            ],
                            'sha256' => [
                                'type' => [
                                    'string',
                                    'null',
                                ],
                            ],
                        ],
                        'required' => [
                            'nodeId',
                            'driveId',
                            'name',
                            'kind',
                        ],
                        'type' => 'object',
                    ],
                ],
                '$schema' => 'https://json-schema.org/draft/2020-12/schema',
                'additionalProperties' => false,
                'properties' => [
                    'items' => [
                        'items' => [
                            '$ref' => '#/$defs/BatchNodeMetaDto',
                        ],
                        'type' => 'array',
                    ],
                ],
                'required' => [
                    'items',
                ],
                'type' => 'object',
            ],
            'contract_hash' => 'jcs-sha256-v1:c81e1339f1f66696f7e1a4137ff8191aaa653e936f7829b3191f23daae2953b9',
        ],
        'files.nodes.move' => [
            'operation_id' => 'files.nodes.move',
            'module_slug' => 'document_vault',
            'handler_class' => 'FlexCrm\\Modules\\DocumentVault\\Application\\Actions\\MoveNodeAction',
            'input_class' => 'FlexCrm\\Modules\\DocumentVault\\Application\\Actions\\MoveNodeInput',
            'output_class' => 'FlexCrm\\Modules\\DocumentVault\\Application\\Actions\\MoveNodeOutput',
            'mutation' => true,
            'idempotency_policy' => 'required_jcs_24h',
            'hitl_policy' => 'required_confirmation_gate',
            'transactional' => true,
            'default_timeout_ms' => 5000,
            'summary' => 'Move a Vault node to another folder/drive with HITL confirmation and LegalHold enforcement.',
            'rest' => [
                'method' => 'POST',
                'path' => '/api/v1/files/nodes/{nodeId}/move',
                'version' => 'v1',
                'successStatus' => 200,
                'middleware' => [],
            ],
            'wire' => [
                'method' => 'POST',
                'path' => '/internal/v1/files/nodes/move',
                'allowedCallers' => [
                    'ai',
                    'crm',
                    'files',
                ],
                'mutation' => true,
                'minCallerBudgetMs' => 201,
                'minReceiverBudgetMs' => 151,
            ],
            'mcp' => [
                'name' => 'files_move_node',
                'description' => 'Move a file or folder node to another folder or drive following human confirmation.',
                'readOnlyHint' => false,
                'destructiveHint' => true,
                'idempotentHint' => true,
                'openWorldHint' => false,
                'pinnedDiscovery' => false,
            ],
            'entitlements' => [
                [
                    'appSlot' => 'plan:base',
                    'featureKey' => 'files.core.enabled',
                    'minRemaining' => 1,
                    'quotaKey' => null,
                    'requiresUserSeat' => false,
                ],
            ],
            'permissions' => [
                [
                    'entityType' => null,
                    'permissionKey' => 'files.node.move',
                    'resourceParam' => null,
                ],
            ],
            'input_schema' => [
                '$schema' => 'https://json-schema.org/draft/2020-12/schema',
                'additionalProperties' => false,
                'properties' => [
                    'confirmationToken' => [
                        'type' => [
                            'string',
                            'null',
                        ],
                    ],
                    'newName' => [
                        'type' => [
                            'string',
                            'null',
                        ],
                    ],
                    'nodeId' => [
                        'type' => 'string',
                    ],
                    'targetDriveId' => [
                        'type' => 'string',
                    ],
                    'targetParentId' => [
                        'type' => [
                            'string',
                            'null',
                        ],
                    ],
                ],
                'required' => [
                    'nodeId',
                    'targetDriveId',
                ],
                'type' => 'object',
            ],
            'output_schema' => [
                '$schema' => 'https://json-schema.org/draft/2020-12/schema',
                'additionalProperties' => false,
                'properties' => [
                    'nodeId' => [
                        'type' => 'string',
                    ],
                    'outboxEvent' => [
                        'type' => 'string',
                    ],
                    'targetDriveId' => [
                        'type' => 'string',
                    ],
                    'targetParentId' => [
                        'type' => [
                            'string',
                            'null',
                        ],
                    ],
                ],
                'required' => [
                    'nodeId',
                    'targetDriveId',
                    'outboxEvent',
                ],
                'type' => 'object',
            ],
            'contract_hash' => 'jcs-sha256-v1:5cc051bb73826282c4b600ae348cec7e4a3810f286c3276362b68851271c6ebc',
        ],
        'files.nodes.promote_from_personal_drive' => [
            'operation_id' => 'files.nodes.promote_from_personal_drive',
            'module_slug' => 'document_vault',
            'handler_class' => 'FlexCrm\\Modules\\DocumentVault\\Application\\Actions\\PromotePersonalNodeAction',
            'input_class' => 'FlexCrm\\Modules\\DocumentVault\\Application\\Actions\\PromotePersonalNodeInput',
            'output_class' => 'FlexCrm\\Modules\\DocumentVault\\Application\\Actions\\PromotePersonalNodeOutput',
            'mutation' => true,
            'idempotency_policy' => 'required_jcs_24h',
            'hitl_policy' => 'optional_elicitation',
            'transactional' => true,
            'default_timeout_ms' => 5000,
            'summary' => 'Promote a node from PersonalDrive to ProjectDrive or EntityDrive without copying S3 blobs (ConditionalOnTaint).',
            'rest' => [
                'method' => 'POST',
                'path' => '/api/v1/files/nodes/{nodeId}/promote',
                'version' => 'v1',
                'successStatus' => 200,
                'middleware' => [],
            ],
            'wire' => [
                'method' => 'POST',
                'path' => '/internal/v1/files/nodes/promote-from-personal-drive',
                'allowedCallers' => [
                    'ai',
                    'crm',
                    'files',
                ],
                'mutation' => true,
                'minCallerBudgetMs' => 201,
                'minReceiverBudgetMs' => 151,
            ],
            'mcp' => [
                'name' => 'files_promote_from_personal_drive',
                'description' => 'Promote a file node from PersonalDrive into a ProjectDrive or EntityDrive without copying blobs.',
                'readOnlyHint' => false,
                'destructiveHint' => false,
                'idempotentHint' => true,
                'openWorldHint' => false,
                'pinnedDiscovery' => false,
            ],
            'entitlements' => [
                [
                    'appSlot' => 'plan:base',
                    'featureKey' => 'files.core.enabled',
                    'minRemaining' => 1,
                    'quotaKey' => null,
                    'requiresUserSeat' => false,
                ],
            ],
            'permissions' => [
                [
                    'entityType' => null,
                    'permissionKey' => 'files.node.create',
                    'resourceParam' => null,
                ],
            ],
            'input_schema' => [
                '$schema' => 'https://json-schema.org/draft/2020-12/schema',
                'additionalProperties' => false,
                'properties' => [
                    'confirmationToken' => [
                        'type' => [
                            'string',
                            'null',
                        ],
                    ],
                    'newName' => [
                        'type' => [
                            'string',
                            'null',
                        ],
                    ],
                    'nodeId' => [
                        'type' => 'string',
                    ],
                    'tainted' => [
                        'type' => 'boolean',
                    ],
                    'targetDriveId' => [
                        'type' => 'string',
                    ],
                    'targetParentId' => [
                        'type' => [
                            'string',
                            'null',
                        ],
                    ],
                ],
                'required' => [
                    'nodeId',
                    'targetDriveId',
                ],
                'type' => 'object',
            ],
            'output_schema' => [
                '$schema' => 'https://json-schema.org/draft/2020-12/schema',
                'additionalProperties' => false,
                'properties' => [
                    'blobId' => [
                        'type' => 'string',
                    ],
                    'nodeId' => [
                        'type' => 'string',
                    ],
                    'outboxEvent' => [
                        'type' => 'string',
                    ],
                    's3CopiesPerformed' => [
                        'type' => 'integer',
                    ],
                    'targetDriveId' => [
                        'type' => 'string',
                    ],
                    'targetProfile' => [
                        'type' => 'string',
                    ],
                ],
                'required' => [
                    'nodeId',
                    'targetDriveId',
                    'targetProfile',
                    'blobId',
                    's3CopiesPerformed',
                    'outboxEvent',
                ],
                'type' => 'object',
            ],
            'contract_hash' => 'jcs-sha256-v1:dd8845a17757f567ca3363412b283c6afb11501cb1102e731a8c3901034a0cb5',
        ],
        'files.nodes.request_erasure' => [
            'operation_id' => 'files.nodes.request_erasure',
            'module_slug' => 'document_vault',
            'handler_class' => 'FlexCrm\\Modules\\DocumentVault\\Application\\Actions\\RequestNodesErasureAction',
            'input_class' => 'FlexCrm\\Modules\\DocumentVault\\Application\\Actions\\RequestNodesErasureInput',
            'output_class' => 'FlexCrm\\Modules\\DocumentVault\\Application\\Actions\\RequestNodesErasureOutput',
            'mutation' => true,
            'idempotency_policy' => 'required_jcs_30d',
            'hitl_policy' => 'none',
            'transactional' => true,
            'default_timeout_ms' => 5000,
            'summary' => 'Evaluate LegalHolds and perform Phase 1 DEK crypto-shredding for 152-FZ erasure.',
            'rest' => [
                'method' => 'POST',
                'path' => '/api/v1/files/erasure-jobs',
                'version' => 'v1',
                'successStatus' => 200,
                'middleware' => [],
            ],
            'wire' => [
                'method' => 'POST',
                'path' => '/internal/v1/files/nodes/request-erasure',
                'allowedCallers' => [
                    'central',
                    'crm',
                    'feed',
                    'messenger',
                ],
                'mutation' => true,
                'minCallerBudgetMs' => 201,
                'minReceiverBudgetMs' => 151,
            ],
            'mcp' => null,
            'entitlements' => [
                [
                    'appSlot' => 'plan:base',
                    'featureKey' => null,
                    'minRemaining' => 1,
                    'quotaKey' => null,
                    'requiresUserSeat' => false,
                ],
            ],
            'permissions' => [
                [
                    'entityType' => null,
                    'permissionKey' => 'compliance.erasure.execute',
                    'resourceParam' => null,
                ],
            ],
            'input_schema' => [
                '$schema' => 'https://json-schema.org/draft/2020-12/schema',
                'additionalProperties' => false,
                'properties' => [
                    'legalBasis' => [
                        'type' => 'string',
                    ],
                    'nodeIds' => [
                        'items' => [
                            'type' => 'string',
                        ],
                        'type' => 'array',
                    ],
                    'orchestratorRunId' => [
                        'type' => 'string',
                    ],
                    'pitrHorizonHours' => [
                        'type' => [
                            'integer',
                            'null',
                        ],
                    ],
                    'statutoryDeadlineAt' => [
                        'type' => 'string',
                    ],
                    'subjectPersonId' => [
                        'type' => [
                            'string',
                            'null',
                        ],
                    ],
                ],
                'required' => [
                    'orchestratorRunId',
                    'legalBasis',
                    'statutoryDeadlineAt',
                ],
                'type' => 'object',
            ],
            'output_schema' => [
                '$schema' => 'https://json-schema.org/draft/2020-12/schema',
                'additionalProperties' => false,
                'properties' => [
                    'blockedTargetIds' => [
                        'items' => [
                            'type' => 'string',
                        ],
                        'type' => 'array',
                    ],
                    'dekShredLsn' => [
                        'type' => [
                            'string',
                            'null',
                        ],
                    ],
                    'erasureJobId' => [
                        'type' => 'string',
                    ],
                    'jcsDigest' => [
                        'type' => 'string',
                    ],
                    'pitrSafeAfterIso' => [
                        'type' => [
                            'string',
                            'null',
                        ],
                    ],
                    'shreddedTargetIds' => [
                        'items' => [
                            'type' => 'string',
                        ],
                        'type' => 'array',
                    ],
                    'state' => [
                        'type' => 'string',
                    ],
                ],
                'required' => [
                    'erasureJobId',
                    'state',
                    'shreddedTargetIds',
                    'blockedTargetIds',
                    'jcsDigest',
                ],
                'type' => 'object',
            ],
            'contract_hash' => 'jcs-sha256-v1:acda38c61b97db9b33690e08f0514f3683fdd1333a5a899727b68d6a296ddf61',
        ],
        'files.nodes.search' => [
            'operation_id' => 'files.nodes.search',
            'module_slug' => 'document_vault',
            'handler_class' => 'FlexCrm\\Modules\\DocumentVault\\Application\\Queries\\SearchNodesQuery',
            'input_class' => 'FlexCrm\\Modules\\DocumentVault\\Application\\Queries\\SearchNodesInput',
            'output_class' => 'FlexCrm\\Modules\\DocumentVault\\Application\\Queries\\SearchNodesOutput',
            'mutation' => false,
            'idempotency_policy' => 'none',
            'hitl_policy' => 'none',
            'transactional' => true,
            'default_timeout_ms' => 5000,
            'summary' => 'Search visible nodes up to 50 items with keyset pagination and <= 2500 token budget.',
            'rest' => [
                'method' => 'GET',
                'path' => '/api/v1/files/nodes/search',
                'version' => 'v1',
                'successStatus' => 200,
                'middleware' => [],
            ],
            'wire' => [
                'method' => 'POST',
                'path' => '/internal/v1/files/nodes/search',
                'allowedCallers' => [
                    'ai',
                    'crm',
                    'files',
                ],
                'mutation' => false,
                'minCallerBudgetMs' => 201,
                'minReceiverBudgetMs' => 151,
            ],
            'mcp' => [
                'name' => 'files_search_nodes',
                'description' => 'Search visible nodes using the active role and ACL commit watermark.',
                'readOnlyHint' => true,
                'destructiveHint' => false,
                'idempotentHint' => false,
                'openWorldHint' => false,
                'pinnedDiscovery' => false,
            ],
            'entitlements' => [
                [
                    'appSlot' => 'plan:base',
                    'featureKey' => 'files.core.enabled',
                    'minRemaining' => 1,
                    'quotaKey' => null,
                    'requiresUserSeat' => false,
                ],
            ],
            'permissions' => [
                [
                    'entityType' => null,
                    'permissionKey' => 'files.node.view',
                    'resourceParam' => null,
                ],
            ],
            'input_schema' => [
                '$schema' => 'https://json-schema.org/draft/2020-12/schema',
                'additionalProperties' => false,
                'properties' => [
                    'after' => [
                        'type' => [
                            'string',
                            'null',
                        ],
                    ],
                    'driveId' => [
                        'type' => [
                            'string',
                            'null',
                        ],
                    ],
                    'limit' => [
                        'type' => 'integer',
                    ],
                    'query' => [
                        'type' => 'string',
                    ],
                ],
                'required' => [
                    'query',
                ],
                'type' => 'object',
            ],
            'output_schema' => [
                '$defs' => [
                    'SearchNodeItemDto' => [
                        'additionalProperties' => false,
                        'properties' => [
                            'byteSize' => [
                                'type' => [
                                    'integer',
                                    'null',
                                ],
                            ],
                            'driveId' => [
                                'type' => 'string',
                            ],
                            'kind' => [
                                'type' => 'string',
                            ],
                            'mimeType' => [
                                'type' => [
                                    'string',
                                    'null',
                                ],
                            ],
                            'name' => [
                                'type' => 'string',
                            ],
                            'nodeId' => [
                                'type' => 'string',
                            ],
                        ],
                        'required' => [
                            'nodeId',
                            'driveId',
                            'name',
                            'kind',
                        ],
                        'type' => 'object',
                    ],
                ],
                '$schema' => 'https://json-schema.org/draft/2020-12/schema',
                'additionalProperties' => false,
                'properties' => [
                    'items' => [
                        'items' => [
                            '$ref' => '#/$defs/SearchNodeItemDto',
                        ],
                        'type' => 'array',
                    ],
                    'nextCursor' => [
                        'type' => [
                            'string',
                            'null',
                        ],
                    ],
                ],
                'required' => [
                    'items',
                ],
                'type' => 'object',
            ],
            'contract_hash' => 'jcs-sha256-v1:9e92ac6f5b48e729e71f46028dcf7573c12b8562633f9eca31ffd1536cf79f10',
        ],
        'files.nodes.update_grant' => [
            'operation_id' => 'files.nodes.update_grant',
            'module_slug' => 'document_vault',
            'handler_class' => 'FlexCrm\\Modules\\DocumentVault\\Application\\Actions\\UpdateNodeGrantAction',
            'input_class' => 'FlexCrm\\Modules\\DocumentVault\\Application\\Actions\\UpdateNodeGrantInput',
            'output_class' => 'FlexCrm\\Modules\\DocumentVault\\Application\\Actions\\UpdateNodeGrantOutput',
            'mutation' => true,
            'idempotency_policy' => 'required_jcs_24h',
            'hitl_policy' => 'required_confirmation_gate',
            'transactional' => true,
            'default_timeout_ms' => 5000,
            'summary' => 'Update a node ACL grant or TTL-bounded external share link with mandatory HITL confirmation.',
            'rest' => [
                'method' => 'PATCH',
                'path' => '/api/v1/files/nodes/{nodeId}/grants',
                'version' => 'v1',
                'successStatus' => 200,
                'middleware' => [],
            ],
            'wire' => [
                'method' => 'POST',
                'path' => '/internal/v1/files/nodes/update-grant',
                'allowedCallers' => [
                    'ai',
                    'crm',
                    'files',
                ],
                'mutation' => true,
                'minCallerBudgetMs' => 201,
                'minReceiverBudgetMs' => 151,
            ],
            'mcp' => [
                'name' => 'files_update_node_grant',
                'description' => 'Change one node grant following human confirmation and a live manage-permissions check.',
                'readOnlyHint' => false,
                'destructiveHint' => true,
                'idempotentHint' => true,
                'openWorldHint' => false,
                'pinnedDiscovery' => false,
            ],
            'entitlements' => [
                [
                    'appSlot' => 'plan:base',
                    'featureKey' => 'files.core.enabled',
                    'minRemaining' => 1,
                    'quotaKey' => null,
                    'requiresUserSeat' => false,
                ],
            ],
            'permissions' => [
                [
                    'entityType' => null,
                    'permissionKey' => 'files.acl.manage',
                    'resourceParam' => null,
                ],
            ],
            'input_schema' => [
                '$schema' => 'https://json-schema.org/draft/2020-12/schema',
                'additionalProperties' => false,
                'properties' => [
                    'confirmationToken' => [
                        'type' => [
                            'string',
                            'null',
                        ],
                    ],
                    'externalShareTtlIso' => [
                        'type' => [
                            'string',
                            'null',
                        ],
                    ],
                    'grantRole' => [
                        'type' => 'string',
                    ],
                    'nodeId' => [
                        'type' => 'string',
                    ],
                    'subjectId' => [
                        'type' => 'string',
                    ],
                    'subjectKind' => [
                        'type' => 'string',
                    ],
                ],
                'required' => [
                    'nodeId',
                    'subjectKind',
                    'subjectId',
                    'grantRole',
                ],
                'type' => 'object',
            ],
            'output_schema' => [
                '$schema' => 'https://json-schema.org/draft/2020-12/schema',
                'additionalProperties' => false,
                'properties' => [
                    'externalShareTtlIso' => [
                        'type' => [
                            'string',
                            'null',
                        ],
                    ],
                    'grantRole' => [
                        'type' => 'string',
                    ],
                    'nodeId' => [
                        'type' => 'string',
                    ],
                    'outboxEvents' => [
                        'items' => [
                            'type' => 'string',
                        ],
                        'type' => 'array',
                    ],
                    'subjectId' => [
                        'type' => 'string',
                    ],
                    'subjectKind' => [
                        'type' => 'string',
                    ],
                ],
                'required' => [
                    'nodeId',
                    'subjectKind',
                    'subjectId',
                    'grantRole',
                    'outboxEvents',
                ],
                'type' => 'object',
            ],
            'contract_hash' => 'jcs-sha256-v1:16ec0773a5108d05eb46c3fcacf55521320f055e5cb7b3b2fd77d5ad67e04276',
        ],
        'files.revisions.commit_rendered' => [
            'operation_id' => 'files.revisions.commit_rendered',
            'module_slug' => 'document_templates',
            'handler_class' => 'FlexCrm\\Modules\\DocumentTemplates\\Application\\Actions\\CommitRenderedRevisionAction',
            'input_class' => 'FlexCrm\\Modules\\DocumentTemplates\\Application\\Actions\\CommitRenderedRevisionInput',
            'output_class' => 'FlexCrm\\Modules\\DocumentTemplates\\Application\\Actions\\CommitRenderedRevisionOutput',
            'mutation' => true,
            'idempotency_policy' => 'required_jcs_24h',
            'hitl_policy' => 'none',
            'transactional' => true,
            'default_timeout_ms' => 5000,
            'summary' => 'Commit a clean rendered document revision to a Vault node in one short PG transaction.',
            'rest' => null,
            'wire' => [
                'method' => 'POST',
                'path' => '/internal/v1/files/revisions/commit-rendered',
                'allowedCallers' => [
                    'crm',
                    'feed',
                    'files',
                    'messenger',
                ],
                'mutation' => true,
                'minCallerBudgetMs' => 201,
                'minReceiverBudgetMs' => 151,
            ],
            'mcp' => null,
            'entitlements' => [
                [
                    'appSlot' => 'plan:base',
                    'featureKey' => null,
                    'minRemaining' => 1,
                    'quotaKey' => null,
                    'requiresUserSeat' => false,
                ],
            ],
            'permissions' => [
                [
                    'entityType' => null,
                    'permissionKey' => 'wire.files.commit_rendered',
                    'resourceParam' => null,
                ],
            ],
            'input_schema' => [
                '$schema' => 'https://json-schema.org/draft/2020-12/schema',
                'additionalProperties' => false,
                'properties' => [
                    'approvedProposalId' => [
                        'type' => [
                            'string',
                            'null',
                        ],
                    ],
                    'blobId' => [
                        'type' => 'string',
                    ],
                    'expectedSha256' => [
                        'type' => [
                            'string',
                            'null',
                        ],
                    ],
                    'expectedVersion' => [
                        'type' => 'integer',
                    ],
                    'renderJobId' => [
                        'type' => 'string',
                    ],
                    'targetDriveId' => [
                        'type' => 'string',
                    ],
                    'targetNodeId' => [
                        'type' => 'string',
                    ],
                ],
                'required' => [
                    'renderJobId',
                    'targetNodeId',
                    'blobId',
                ],
                'type' => 'object',
            ],
            'output_schema' => [
                '$schema' => 'https://json-schema.org/draft/2020-12/schema',
                'additionalProperties' => false,
                'properties' => [
                    'outboxEvents' => [
                        'items' => [
                            'type' => 'string',
                        ],
                        'type' => 'array',
                    ],
                    'outboxTargetCells' => [
                        'items' => [
                            'type' => 'string',
                        ],
                        'type' => 'array',
                    ],
                    'renderJobId' => [
                        'type' => 'string',
                    ],
                    'revisionId' => [
                        'type' => 'string',
                    ],
                    'status' => [
                        'type' => 'string',
                    ],
                    'targetNodeId' => [
                        'type' => 'string',
                    ],
                    'txDurationMs' => [
                        'type' => 'integer',
                    ],
                    'vaulterRef' => [
                        'type' => 'string',
                    ],
                ],
                'required' => [
                    'renderJobId',
                    'targetNodeId',
                    'revisionId',
                    'vaulterRef',
                    'status',
                    'txDurationMs',
                    'outboxEvents',
                    'outboxTargetCells',
                ],
                'type' => 'object',
            ],
            'contract_hash' => 'jcs-sha256-v1:e41faaf2cf78718ddaeb00131ec3c78aebcb703bee24eec84fc4f95935abe687',
        ],
        'files.templates.render_to_folder' => [
            'operation_id' => 'files.templates.render_to_folder',
            'module_slug' => 'document_templates',
            'handler_class' => 'FlexCrm\\Modules\\DocumentTemplates\\Application\\Actions\\RenderTemplateToFolderAction',
            'input_class' => 'FlexCrm\\Modules\\DocumentTemplates\\Application\\Actions\\RenderTemplateToFolderInput',
            'output_class' => 'FlexCrm\\Modules\\DocumentTemplates\\Application\\Actions\\RenderTemplateToFolderOutput',
            'mutation' => true,
            'idempotency_policy' => 'required_jcs_24h',
            'hitl_policy' => 'none',
            'transactional' => true,
            'default_timeout_ms' => 5000,
            'summary' => 'Render a document template into a target folder inside the hardened bwrap sandbox.',
            'rest' => null,
            'wire' => [
                'method' => 'POST',
                'path' => '/internal/v1/files/templates/render-to-folder',
                'allowedCallers' => [
                    'crm',
                    'files',
                ],
                'mutation' => true,
                'minCallerBudgetMs' => 201,
                'minReceiverBudgetMs' => 151,
            ],
            'mcp' => null,
            'entitlements' => [
                [
                    'appSlot' => 'plan:base',
                    'featureKey' => null,
                    'minRemaining' => 1,
                    'quotaKey' => null,
                    'requiresUserSeat' => false,
                ],
            ],
            'permissions' => [
                [
                    'entityType' => null,
                    'permissionKey' => 'templates.template.render',
                    'resourceParam' => null,
                ],
            ],
            'input_schema' => [
                '$schema' => 'https://json-schema.org/draft/2020-12/schema',
                'additionalProperties' => false,
                'properties' => [
                    'outputFormat' => [
                        'type' => 'string',
                    ],
                    'payloadJson' => [
                        'type' => 'string',
                    ],
                    'sourceEntityId' => [
                        'type' => [
                            'string',
                            'null',
                        ],
                    ],
                    'sourceEntityType' => [
                        'type' => [
                            'string',
                            'null',
                        ],
                    ],
                    'targetDriveId' => [
                        'type' => 'string',
                    ],
                    'targetFolderNodeId' => [
                        'type' => 'string',
                    ],
                    'templateCode' => [
                        'type' => 'string',
                    ],
                ],
                'required' => [
                    'templateCode',
                    'targetDriveId',
                    'targetFolderNodeId',
                ],
                'type' => 'object',
            ],
            'output_schema' => [
                '$schema' => 'https://json-schema.org/draft/2020-12/schema',
                'additionalProperties' => false,
                'properties' => [
                    'byteSize' => [
                        'type' => 'integer',
                    ],
                    'httpStatus' => [
                        'type' => 'integer',
                    ],
                    'outboxEvents' => [
                        'items' => [
                            'type' => 'string',
                        ],
                        'type' => 'array',
                    ],
                    'outputFormat' => [
                        'type' => 'string',
                    ],
                    'renderJobId' => [
                        'type' => 'string',
                    ],
                    'sha256' => [
                        'type' => [
                            'string',
                            'null',
                        ],
                    ],
                    'status' => [
                        'type' => 'string',
                    ],
                    'targetDriveId' => [
                        'type' => 'string',
                    ],
                    'targetFolderNodeId' => [
                        'type' => 'string',
                    ],
                    'vaulterRef' => [
                        'type' => [
                            'string',
                            'null',
                        ],
                    ],
                ],
                'required' => [
                    'renderJobId',
                    'status',
                    'httpStatus',
                    'outputFormat',
                    'targetDriveId',
                    'targetFolderNodeId',
                    'byteSize',
                    'outboxEvents',
                ],
                'type' => 'object',
            ],
            'contract_hash' => 'jcs-sha256-v1:970bf03b2ea3c4b6e00e3cbb0f4efd2affb2dac913d5feded16a6bb708aab51f',
        ],
        'files.uploads.create_session' => [
            'operation_id' => 'files.uploads.create_session',
            'module_slug' => 'document_vault',
            'handler_class' => 'FlexCrm\\Modules\\DocumentVault\\Application\\Actions\\CreateUploadSessionAction',
            'input_class' => 'FlexCrm\\Modules\\DocumentVault\\Application\\Actions\\CreateUploadSessionInput',
            'output_class' => 'FlexCrm\\Modules\\DocumentVault\\Application\\Actions\\CreateUploadSessionOutput',
            'mutation' => true,
            'idempotency_policy' => 'required_jcs_24h',
            'hitl_policy' => 'none',
            'transactional' => true,
            'default_timeout_ms' => 5000,
            'summary' => 'Create a 4 MiB chunked TUS 1.0.0 upload session (0 S3/ClamAV I/O).',
            'rest' => [
                'method' => 'POST',
                'path' => '/api/v1/files/uploads/sessions',
                'version' => 'v1',
                'successStatus' => 201,
                'middleware' => [],
            ],
            'wire' => [
                'method' => 'POST',
                'path' => '/internal/v1/files/uploads/create-session',
                'allowedCallers' => [
                    'ai',
                    'crm',
                    'feed',
                    'files',
                    'messenger',
                ],
                'mutation' => true,
                'minCallerBudgetMs' => 201,
                'minReceiverBudgetMs' => 151,
            ],
            'mcp' => null,
            'entitlements' => [
                [
                    'appSlot' => 'plan:base',
                    'featureKey' => null,
                    'minRemaining' => 1,
                    'quotaKey' => 'storage.active_bytes',
                    'requiresUserSeat' => false,
                ],
            ],
            'permissions' => [
                [
                    'entityType' => null,
                    'permissionKey' => 'files.node.create',
                    'resourceParam' => null,
                ],
            ],
            'input_schema' => [
                '$schema' => 'https://json-schema.org/draft/2020-12/schema',
                'additionalProperties' => false,
                'properties' => [
                    'byteSize' => [
                        'type' => 'integer',
                    ],
                    'callerService' => [
                        'type' => 'string',
                    ],
                    'clientUploadKey' => [
                        'type' => 'string',
                    ],
                    'driveId' => [
                        'type' => 'string',
                    ],
                    'mimeType' => [
                        'type' => 'string',
                    ],
                    'name' => [
                        'type' => 'string',
                    ],
                    'parentId' => [
                        'type' => [
                            'string',
                            'null',
                        ],
                    ],
                    'quotaRemainingBytes' => [
                        'type' => [
                            'integer',
                            'null',
                        ],
                    ],
                    'sha256' => [
                        'type' => [
                            'string',
                            'null',
                        ],
                    ],
                ],
                'required' => [
                    'driveId',
                    'byteSize',
                ],
                'type' => 'object',
            ],
            'output_schema' => [
                '$schema' => 'https://json-schema.org/draft/2020-12/schema',
                'additionalProperties' => false,
                'properties' => [
                    'chunkSizeBytes' => [
                        'type' => 'integer',
                    ],
                    'expiresAt' => [
                        'type' => 'string',
                    ],
                    'jcsDigest' => [
                        'type' => 'string',
                    ],
                    'uploadId' => [
                        'type' => 'string',
                    ],
                    'uploadToken' => [
                        'type' => 'string',
                    ],
                ],
                'required' => [
                    'uploadId',
                    'uploadToken',
                    'expiresAt',
                    'chunkSizeBytes',
                    'jcsDigest',
                ],
                'type' => 'object',
            ],
            'contract_hash' => 'jcs-sha256-v1:28aa3faf0a4a88b1cee117be262c0e060268e8f2c267ee19f95acdf799e54b56',
        ],
        'sheets.ranges.export_csv' => [
            'operation_id' => 'sheets.ranges.export_csv',
            'module_slug' => 'spreadsheets',
            'handler_class' => 'FlexCrm\\Modules\\Spreadsheets\\Application\\Actions\\ExportRangeCsvAction',
            'input_class' => 'FlexCrm\\Modules\\Spreadsheets\\Application\\Actions\\ExportRangeCsvInput',
            'output_class' => 'FlexCrm\\Modules\\Spreadsheets\\Application\\Actions\\ExportRangeCsvOutput',
            'mutation' => true,
            'idempotency_policy' => 'required_jcs_24h',
            'hitl_policy' => 'optional_elicitation',
            'transactional' => true,
            'default_timeout_ms' => 5000,
            'summary' => 'Export up to 2,000 spreadsheet rows to CSV with CWE-1236 formula neutralization.',
            'rest' => [
                'method' => 'POST',
                'path' => '/api/v1/sheets/workbooks/{nodeId}/export-csv',
                'version' => 'v1',
                'successStatus' => 200,
                'middleware' => [],
            ],
            'wire' => [
                'method' => 'POST',
                'path' => '/internal/v1/sheets/ranges/export-csv',
                'allowedCallers' => [
                    'ai',
                    'files',
                ],
                'mutation' => true,
                'minCallerBudgetMs' => 201,
                'minReceiverBudgetMs' => 151,
            ],
            'mcp' => [
                'name' => 'sheets_export_range_csv',
                'description' => 'Export up to 2000 rows from a spreadsheet range to CSV with mandatory CWE-1236 neutralization.',
                'readOnlyHint' => false,
                'destructiveHint' => false,
                'idempotentHint' => true,
                'openWorldHint' => false,
                'pinnedDiscovery' => false,
            ],
            'entitlements' => [
                [
                    'appSlot' => 'addon:sheets',
                    'featureKey' => 'sheets.core.enabled',
                    'minRemaining' => 1,
                    'quotaKey' => null,
                    'requiresUserSeat' => false,
                ],
            ],
            'permissions' => [
                [
                    'entityType' => null,
                    'permissionKey' => 'sheets.workbook.export',
                    'resourceParam' => null,
                ],
            ],
            'input_schema' => [
                '$schema' => 'https://json-schema.org/draft/2020-12/schema',
                'additionalProperties' => false,
                'properties' => [
                    'nodeId' => [
                        'type' => 'string',
                    ],
                    'range' => [
                        'type' => 'string',
                    ],
                    'sheetId' => [
                        'type' => 'string',
                    ],
                ],
                'required' => [
                    'nodeId',
                    'sheetId',
                    'range',
                ],
                'type' => 'object',
            ],
            'output_schema' => [
                '$schema' => 'https://json-schema.org/draft/2020-12/schema',
                'additionalProperties' => false,
                'properties' => [
                    'csvContent' => [
                        'type' => 'string',
                    ],
                    'nodeId' => [
                        'type' => 'string',
                    ],
                    'outboxEvent' => [
                        'type' => 'string',
                    ],
                    'rowCount' => [
                        'type' => 'integer',
                    ],
                ],
                'required' => [
                    'nodeId',
                    'rowCount',
                    'csvContent',
                    'outboxEvent',
                ],
                'type' => 'object',
            ],
            'contract_hash' => 'jcs-sha256-v1:92275c93e69283dae9ce2bfe2b054f82e274a528da0ea01ce39140cf74756b79',
        ],
        'sheets.ranges.read' => [
            'operation_id' => 'sheets.ranges.read',
            'module_slug' => 'spreadsheets',
            'handler_class' => 'FlexCrm\\Modules\\Spreadsheets\\Application\\Queries\\ReadSheetRangeQuery',
            'input_class' => 'FlexCrm\\Modules\\Spreadsheets\\Application\\Queries\\ReadSheetRangeInput',
            'output_class' => 'FlexCrm\\Modules\\Spreadsheets\\Application\\Queries\\ReadSheetRangeOutput',
            'mutation' => false,
            'idempotency_policy' => 'none',
            'hitl_policy' => 'none',
            'transactional' => true,
            'default_timeout_ms' => 5000,
            'summary' => 'Read up to 500 cells from a spreadsheet range with workbook_rev and 900s AEAD read_token.',
            'rest' => [
                'method' => 'GET',
                'path' => '/api/v1/sheets/workbooks/{nodeId}/range',
                'version' => 'v1',
                'successStatus' => 200,
                'middleware' => [],
            ],
            'wire' => [
                'method' => 'POST',
                'path' => '/internal/v1/sheets/ranges/read',
                'allowedCallers' => [
                    'ai',
                    'files',
                ],
                'mutation' => false,
                'minCallerBudgetMs' => 201,
                'minReceiverBudgetMs' => 151,
            ],
            'mcp' => [
                'name' => 'sheets_read_sheet_range',
                'description' => 'Read up to 500 cells from an authorized spreadsheet range with workbook_rev and a 900s AEAD read_token.',
                'readOnlyHint' => true,
                'destructiveHint' => false,
                'idempotentHint' => false,
                'openWorldHint' => false,
                'pinnedDiscovery' => false,
            ],
            'entitlements' => [
                [
                    'appSlot' => 'addon:sheets',
                    'featureKey' => 'sheets.core.enabled',
                    'minRemaining' => 1,
                    'quotaKey' => null,
                    'requiresUserSeat' => false,
                ],
            ],
            'permissions' => [
                [
                    'entityType' => null,
                    'permissionKey' => 'sheets.workbook.view',
                    'resourceParam' => null,
                ],
            ],
            'input_schema' => [
                '$schema' => 'https://json-schema.org/draft/2020-12/schema',
                'additionalProperties' => false,
                'properties' => [
                    'nodeId' => [
                        'type' => 'string',
                    ],
                    'range' => [
                        'type' => 'string',
                    ],
                    'sheetId' => [
                        'type' => 'string',
                    ],
                ],
                'required' => [
                    'nodeId',
                    'sheetId',
                    'range',
                ],
                'type' => 'object',
            ],
            'output_schema' => [
                '$schema' => 'https://json-schema.org/draft/2020-12/schema',
                'additionalProperties' => false,
                'properties' => [
                    'cells' => [
                        'items' => [
                            'additionalProperties' => [
                                'type' => [
                                    'string',
                                    'integer',
                                    'boolean',
                                    'object',
                                    'array',
                                    'null',
                                ],
                            ],
                            'type' => 'object',
                        ],
                        'type' => 'array',
                    ],
                    'expiresAt' => [
                        'type' => 'string',
                    ],
                    'nodeId' => [
                        'type' => 'string',
                    ],
                    'range' => [
                        'type' => 'string',
                    ],
                    'readToken' => [
                        'type' => 'string',
                    ],
                    'sheetId' => [
                        'type' => 'string',
                    ],
                    'workbookRev' => [
                        'type' => 'integer',
                    ],
                ],
                'required' => [
                    'nodeId',
                    'sheetId',
                    'range',
                    'workbookRev',
                    'cells',
                    'readToken',
                    'expiresAt',
                ],
                'type' => 'object',
            ],
            'contract_hash' => 'jcs-sha256-v1:df035879a7f04c695725e5b2c8781fcb0d8a5c4ea12e3a7cf7e05e036de6476a',
        ],
        'sheets.workbooks.apply_proposal' => [
            'operation_id' => 'sheets.workbooks.apply_proposal',
            'module_slug' => 'spreadsheets',
            'handler_class' => 'FlexCrm\\Modules\\Spreadsheets\\Application\\Actions\\ApplySheetProposalAction',
            'input_class' => 'FlexCrm\\Modules\\Spreadsheets\\Application\\Actions\\ApplySheetProposalInput',
            'output_class' => 'FlexCrm\\Modules\\Spreadsheets\\Application\\Actions\\ApplySheetProposalOutput',
            'mutation' => true,
            'idempotency_policy' => 'required_jcs_24h',
            'hitl_policy' => 'required_confirmation_gate',
            'transactional' => true,
            'default_timeout_ms' => 5000,
            'summary' => 'Apply proposed formulas or cell values via GuardedWorkbookRuntime after human confirmation.',
            'rest' => [
                'method' => 'POST',
                'path' => '/api/v1/sheets/workbooks/{nodeId}/proposals',
                'version' => 'v1',
                'successStatus' => 200,
                'middleware' => [],
            ],
            'wire' => [
                'method' => 'POST',
                'path' => '/internal/v1/sheets/workbooks/apply-proposal',
                'allowedCallers' => [
                    'ai',
                    'files',
                ],
                'mutation' => true,
                'minCallerBudgetMs' => 201,
                'minReceiverBudgetMs' => 151,
            ],
            'mcp' => [
                'name' => 'sheets_propose_formula_or_values',
                'description' => 'Apply proposed formulas or values through GuardedWorkbookRuntime after human confirmation.',
                'readOnlyHint' => false,
                'destructiveHint' => true,
                'idempotentHint' => true,
                'openWorldHint' => false,
                'pinnedDiscovery' => false,
            ],
            'entitlements' => [
                [
                    'appSlot' => 'addon:sheets',
                    'featureKey' => 'sheets.core.enabled',
                    'minRemaining' => 1,
                    'quotaKey' => null,
                    'requiresUserSeat' => false,
                ],
            ],
            'permissions' => [
                [
                    'entityType' => null,
                    'permissionKey' => 'sheets.workbook.edit',
                    'resourceParam' => null,
                ],
            ],
            'input_schema' => [
                '$schema' => 'https://json-schema.org/draft/2020-12/schema',
                'additionalProperties' => false,
                'properties' => [
                    'cells' => [
                        'items' => [
                            'additionalProperties' => false,
                            'properties' => [
                                'c' => [
                                    'type' => 'integer',
                                ],
                                'f' => [
                                    'type' => [
                                        'string',
                                        'null',
                                    ],
                                ],
                                'r' => [
                                    'type' => 'integer',
                                ],
                                't' => [
                                    'type' => [
                                        'integer',
                                        'null',
                                    ],
                                ],
                                'v' => [
                                    'anyOf' => [
                                        [
                                            'type' => 'string',
                                        ],
                                        [
                                            'type' => 'integer',
                                        ],
                                        [
                                            'type' => 'boolean',
                                        ],
                                        [
                                            'type' => 'null',
                                        ],
                                    ],
                                ],
                            ],
                            'required' => [
                                'r',
                                'c',
                            ],
                            'type' => 'object',
                        ],
                        'type' => 'array',
                    ],
                    'confirmationToken' => [
                        'type' => [
                            'string',
                            'null',
                        ],
                    ],
                    'nodeId' => [
                        'type' => 'string',
                    ],
                    'readToken' => [
                        'type' => 'string',
                    ],
                    'sheetId' => [
                        'type' => 'string',
                    ],
                ],
                'required' => [
                    'nodeId',
                    'sheetId',
                    'readToken',
                    'cells',
                ],
                'type' => 'object',
            ],
            'output_schema' => [
                '$schema' => 'https://json-schema.org/draft/2020-12/schema',
                'additionalProperties' => false,
                'properties' => [
                    'appliedCells' => [
                        'items' => [
                            'additionalProperties' => [
                                'type' => [
                                    'string',
                                    'integer',
                                    'boolean',
                                    'object',
                                    'array',
                                    'null',
                                ],
                            ],
                            'type' => 'object',
                        ],
                        'type' => 'array',
                    ],
                    'nodeId' => [
                        'type' => 'string',
                    ],
                    'outboxEvents' => [
                        'items' => [
                            'type' => 'string',
                        ],
                        'type' => 'array',
                    ],
                    'sheetId' => [
                        'type' => 'string',
                    ],
                    'workbookRev' => [
                        'type' => 'integer',
                    ],
                ],
                'required' => [
                    'nodeId',
                    'sheetId',
                    'workbookRev',
                    'appliedCells',
                    'outboxEvents',
                ],
                'type' => 'object',
            ],
            'contract_hash' => 'jcs-sha256-v1:e6ce70e9551afa390c97445dd81fec9377a1056f61b8341f989467148cb7b76b',
        ],
        'sheets.workbooks.describe' => [
            'operation_id' => 'sheets.workbooks.describe',
            'module_slug' => 'spreadsheets',
            'handler_class' => 'FlexCrm\\Modules\\Spreadsheets\\Application\\Queries\\DescribeWorkbookQuery',
            'input_class' => 'FlexCrm\\Modules\\Spreadsheets\\Application\\Queries\\DescribeWorkbookInput',
            'output_class' => 'FlexCrm\\Modules\\Spreadsheets\\Application\\Queries\\DescribeWorkbookOutput',
            'mutation' => false,
            'idempotency_policy' => 'none',
            'hitl_policy' => 'none',
            'transactional' => true,
            'default_timeout_ms' => 5000,
            'summary' => 'Describe a spreadsheet workbook: sheets, dimensions, and protected ranges.',
            'rest' => [
                'method' => 'GET',
                'path' => '/api/v1/sheets/workbooks/{nodeId}',
                'version' => 'v1',
                'successStatus' => 200,
                'middleware' => [],
            ],
            'wire' => [
                'method' => 'POST',
                'path' => '/internal/v1/sheets/workbooks/describe',
                'allowedCallers' => [
                    'ai',
                    'files',
                ],
                'mutation' => false,
                'minCallerBudgetMs' => 201,
                'minReceiverBudgetMs' => 151,
            ],
            'mcp' => [
                'name' => 'sheets_describe_workbook',
                'description' => 'Describe a spreadsheet workbook: sheets, dimensions, and protected ranges.',
                'readOnlyHint' => true,
                'destructiveHint' => false,
                'idempotentHint' => false,
                'openWorldHint' => false,
                'pinnedDiscovery' => false,
            ],
            'entitlements' => [
                [
                    'appSlot' => 'addon:sheets',
                    'featureKey' => 'sheets.core.enabled',
                    'minRemaining' => 1,
                    'quotaKey' => null,
                    'requiresUserSeat' => false,
                ],
            ],
            'permissions' => [
                [
                    'entityType' => null,
                    'permissionKey' => 'sheets.workbook.view',
                    'resourceParam' => null,
                ],
            ],
            'input_schema' => [
                '$schema' => 'https://json-schema.org/draft/2020-12/schema',
                'additionalProperties' => false,
                'properties' => [
                    'nodeId' => [
                        'type' => 'string',
                    ],
                ],
                'required' => [
                    'nodeId',
                ],
                'type' => 'object',
            ],
            'output_schema' => [
                '$schema' => 'https://json-schema.org/draft/2020-12/schema',
                'additionalProperties' => false,
                'properties' => [
                    'legalHoldActive' => [
                        'type' => 'boolean',
                    ],
                    'nodeId' => [
                        'type' => 'string',
                    ],
                    'protectedRanges' => [
                        'items' => [
                            'additionalProperties' => false,
                            'properties' => [
                                'range' => [
                                    'type' => 'string',
                                ],
                                'read_only' => [
                                    'type' => 'boolean',
                                ],
                                'sheet_id' => [
                                    'type' => 'string',
                                ],
                            ],
                            'required' => [
                                'sheet_id',
                                'range',
                                'read_only',
                            ],
                            'type' => 'object',
                        ],
                        'type' => 'array',
                    ],
                    'sheets' => [
                        'items' => [
                            'additionalProperties' => false,
                            'properties' => [
                                'col_count' => [
                                    'type' => 'integer',
                                ],
                                'name' => [
                                    'type' => 'string',
                                ],
                                'row_count' => [
                                    'type' => 'integer',
                                ],
                                'sheet_id' => [
                                    'type' => 'string',
                                ],
                            ],
                            'required' => [
                                'sheet_id',
                                'name',
                                'row_count',
                                'col_count',
                            ],
                            'type' => 'object',
                        ],
                        'type' => 'array',
                    ],
                    'unitId' => [
                        'type' => 'string',
                    ],
                    'workbookRev' => [
                        'type' => 'integer',
                    ],
                ],
                'required' => [
                    'nodeId',
                    'unitId',
                    'workbookRev',
                    'sheets',
                    'protectedRanges',
                ],
                'type' => 'object',
            ],
            'contract_hash' => 'jcs-sha256-v1:8399558f04e706577f773867e5ff6f21b2534970bd35357d01c7e5c10f1ff5a3',
        ],
        'templates.templates.describe_variables' => [
            'operation_id' => 'templates.templates.describe_variables',
            'module_slug' => 'document_templates',
            'handler_class' => 'FlexCrm\\Modules\\DocumentTemplates\\Application\\Queries\\DescribeTemplateVariablesQuery',
            'input_class' => 'FlexCrm\\Modules\\DocumentTemplates\\Application\\Queries\\DescribeTemplateVariablesInput',
            'output_class' => 'FlexCrm\\Modules\\DocumentTemplates\\Application\\Queries\\DescribeTemplateVariablesOutput',
            'mutation' => false,
            'idempotency_policy' => 'none',
            'hitl_policy' => 'none',
            'transactional' => true,
            'default_timeout_ms' => 5000,
            'summary' => 'Return JSON Schema of template variables and EntityRegistry auto-mapping.',
            'rest' => [
                'method' => 'GET',
                'path' => '/api/v1/templates/{templateId}/variables',
                'version' => 'v1',
                'successStatus' => 200,
                'middleware' => [],
            ],
            'wire' => [
                'method' => 'POST',
                'path' => '/internal/v1/templates/templates/describe-variables',
                'allowedCallers' => [
                    'ai',
                    'crm',
                    'files',
                ],
                'mutation' => false,
                'minCallerBudgetMs' => 201,
                'minReceiverBudgetMs' => 151,
            ],
            'mcp' => [
                'name' => 'templates_describe_template_variables',
                'description' => 'Return JSON Schema of template variables and EntityRegistry auto-mapping.',
                'readOnlyHint' => true,
                'destructiveHint' => false,
                'idempotentHint' => true,
                'openWorldHint' => false,
                'pinnedDiscovery' => false,
            ],
            'entitlements' => [
                [
                    'appSlot' => 'plan:base',
                    'featureKey' => 'templates.core.enabled',
                    'minRemaining' => 1,
                    'quotaKey' => null,
                    'requiresUserSeat' => false,
                ],
            ],
            'permissions' => [
                [
                    'entityType' => null,
                    'permissionKey' => 'templates.template.view',
                    'resourceParam' => null,
                ],
            ],
            'input_schema' => [
                '$schema' => 'https://json-schema.org/draft/2020-12/schema',
                'additionalProperties' => false,
                'properties' => [
                    'templateId' => [
                        'type' => 'string',
                    ],
                ],
                'required' => [
                    'templateId',
                ],
                'type' => 'object',
            ],
            'output_schema' => [
                '$schema' => 'https://json-schema.org/draft/2020-12/schema',
                'additionalProperties' => false,
                'properties' => [
                    'code' => [
                        'type' => 'string',
                    ],
                    'engine' => [
                        'type' => 'string',
                    ],
                    'entityMapping' => [
                        'additionalProperties' => [
                            'type' => 'string',
                        ],
                        'type' => 'object',
                    ],
                    'entityScope' => [
                        'type' => 'string',
                    ],
                    'templateId' => [
                        'type' => 'string',
                    ],
                    'variablesSchema' => [
                        'additionalProperties' => [
                            'anyOf' => [
                                [
                                    'type' => 'string',
                                ],
                                [
                                    'type' => 'boolean',
                                ],
                                [
                                    'items' => [
                                        'type' => 'string',
                                    ],
                                    'type' => 'array',
                                ],
                                [
                                    'additionalProperties' => [
                                        'additionalProperties' => [
                                            'anyOf' => [
                                                [
                                                    'type' => 'string',
                                                ],
                                                [
                                                    'type' => 'integer',
                                                ],
                                                [
                                                    'items' => [
                                                        'type' => 'string',
                                                    ],
                                                    'type' => 'array',
                                                ],
                                                [
                                                    'additionalProperties' => [
                                                        'type' => 'string',
                                                    ],
                                                    'type' => 'object',
                                                ],
                                            ],
                                        ],
                                        'type' => 'object',
                                    ],
                                    'type' => 'object',
                                ],
                            ],
                        ],
                        'type' => 'object',
                    ],
                ],
                'required' => [
                    'templateId',
                    'code',
                    'engine',
                    'entityScope',
                    'variablesSchema',
                    'entityMapping',
                ],
                'type' => 'object',
            ],
            'contract_hash' => 'jcs-sha256-v1:0378d567dc817bad819fede4e7f9cf7fa45ba86bd57662c76b3a1d0ac48d61c0',
        ],
        'templates.templates.list' => [
            'operation_id' => 'templates.templates.list',
            'module_slug' => 'document_templates',
            'handler_class' => 'FlexCrm\\Modules\\DocumentTemplates\\Application\\Queries\\ListTemplatesQuery',
            'input_class' => 'FlexCrm\\Modules\\DocumentTemplates\\Application\\Queries\\ListTemplatesInput',
            'output_class' => 'FlexCrm\\Modules\\DocumentTemplates\\Application\\Queries\\ListTemplatesOutput',
            'mutation' => false,
            'idempotency_policy' => 'none',
            'hitl_policy' => 'none',
            'transactional' => true,
            'default_timeout_ms' => 5000,
            'summary' => 'List system (KS-2, KS-3, T-13, UPD, Invoice) and company document templates.',
            'rest' => [
                'method' => 'GET',
                'path' => '/api/v1/templates',
                'version' => 'v1',
                'successStatus' => 200,
                'middleware' => [],
            ],
            'wire' => [
                'method' => 'POST',
                'path' => '/internal/v1/templates/templates/list',
                'allowedCallers' => [
                    'ai',
                    'crm',
                    'files',
                ],
                'mutation' => false,
                'minCallerBudgetMs' => 201,
                'minReceiverBudgetMs' => 151,
            ],
            'mcp' => [
                'name' => 'templates_list_templates',
                'description' => 'List system (KS-2, KS-3, T-13, UPD, Invoice) and company document templates.',
                'readOnlyHint' => true,
                'destructiveHint' => false,
                'idempotentHint' => true,
                'openWorldHint' => false,
                'pinnedDiscovery' => false,
            ],
            'entitlements' => [
                [
                    'appSlot' => 'plan:base',
                    'featureKey' => 'templates.core.enabled',
                    'minRemaining' => 1,
                    'quotaKey' => null,
                    'requiresUserSeat' => false,
                ],
            ],
            'permissions' => [
                [
                    'entityType' => null,
                    'permissionKey' => 'templates.template.view',
                    'resourceParam' => null,
                ],
            ],
            'input_schema' => [
                '$schema' => 'https://json-schema.org/draft/2020-12/schema',
                'additionalProperties' => false,
                'properties' => [
                    'after' => [
                        'type' => [
                            'string',
                            'null',
                        ],
                    ],
                    'engine' => [
                        'type' => [
                            'string',
                            'null',
                        ],
                    ],
                    'entityType' => [
                        'type' => [
                            'string',
                            'null',
                        ],
                    ],
                    'includeSystem' => [
                        'type' => 'boolean',
                    ],
                    'limit' => [
                        'type' => 'integer',
                    ],
                ],
                'type' => 'object',
            ],
            'output_schema' => [
                '$schema' => 'https://json-schema.org/draft/2020-12/schema',
                'additionalProperties' => false,
                'properties' => [
                    'templates' => [
                        'items' => [
                            'additionalProperties' => [
                                'anyOf' => [
                                    [
                                        'type' => 'string',
                                    ],
                                    [
                                        'type' => 'boolean',
                                    ],
                                    [
                                        'items' => [
                                            'type' => 'string',
                                        ],
                                        'type' => 'array',
                                    ],
                                ],
                            ],
                            'type' => 'object',
                        ],
                        'type' => 'array',
                    ],
                    'totalReturned' => [
                        'type' => 'integer',
                    ],
                ],
                'required' => [
                    'templates',
                    'totalReturned',
                ],
                'type' => 'object',
            ],
            'contract_hash' => 'jcs-sha256-v1:6aded9e1728679d2c0fe31d097f4a773d9f50f3989ce40e7f0fa29d6cda9c143',
        ],
        'templates.templates.render_from_entity' => [
            'operation_id' => 'templates.templates.render_from_entity',
            'module_slug' => 'document_templates',
            'handler_class' => 'FlexCrm\\Modules\\DocumentTemplates\\Application\\Actions\\RenderTemplateFromEntityAction',
            'input_class' => 'FlexCrm\\Modules\\DocumentTemplates\\Application\\Actions\\RenderTemplateFromEntityInput',
            'output_class' => 'FlexCrm\\Modules\\DocumentTemplates\\Application\\Actions\\RenderTemplateFromEntityOutput',
            'mutation' => true,
            'idempotency_policy' => 'required_jcs_24h',
            'hitl_policy' => 'required_confirmation_gate',
            'transactional' => true,
            'default_timeout_ms' => 5000,
            'summary' => 'Render a document template from an entity into EntityDrive in pdf_a2b or docx format.',
            'rest' => [
                'method' => 'POST',
                'path' => '/api/v1/templates/{templateId}/render',
                'version' => 'v1',
                'successStatus' => 202,
                'middleware' => [],
            ],
            'wire' => [
                'method' => 'POST',
                'path' => '/internal/v1/templates/templates/render-from-entity',
                'allowedCallers' => [
                    'ai',
                    'crm',
                    'files',
                ],
                'mutation' => true,
                'minCallerBudgetMs' => 201,
                'minReceiverBudgetMs' => 151,
            ],
            'mcp' => [
                'name' => 'templates_render_template_from_entity',
                'description' => 'Render a document template from a CRM entity into EntityDrive as pdf_a2b or docx after confirmation.',
                'readOnlyHint' => false,
                'destructiveHint' => false,
                'idempotentHint' => true,
                'openWorldHint' => false,
                'pinnedDiscovery' => false,
            ],
            'entitlements' => [
                [
                    'appSlot' => 'plan:base',
                    'featureKey' => 'templates.pdf.enabled',
                    'minRemaining' => 1,
                    'quotaKey' => null,
                    'requiresUserSeat' => false,
                ],
            ],
            'permissions' => [
                [
                    'entityType' => null,
                    'permissionKey' => 'templates.template.render',
                    'resourceParam' => null,
                ],
            ],
            'input_schema' => [
                '$schema' => 'https://json-schema.org/draft/2020-12/schema',
                'additionalProperties' => false,
                'properties' => [
                    'entityId' => [
                        'type' => 'string',
                    ],
                    'entityType' => [
                        'type' => 'string',
                    ],
                    'outputFormat' => [
                        'type' => 'string',
                    ],
                    'payloadJson' => [
                        'type' => 'string',
                    ],
                    'templateId' => [
                        'type' => 'string',
                    ],
                ],
                'required' => [
                    'templateId',
                    'entityType',
                    'entityId',
                ],
                'type' => 'object',
            ],
            'output_schema' => [
                '$schema' => 'https://json-schema.org/draft/2020-12/schema',
                'additionalProperties' => false,
                'properties' => [
                    'byteSize' => [
                        'type' => 'integer',
                    ],
                    'httpStatus' => [
                        'type' => 'integer',
                    ],
                    'maxOutputTokens' => [
                        'type' => 'integer',
                    ],
                    'nodeId' => [
                        'type' => [
                            'string',
                            'null',
                        ],
                    ],
                    'outboxEvents' => [
                        'items' => [
                            'type' => 'string',
                        ],
                        'type' => 'array',
                    ],
                    'outputFormat' => [
                        'type' => 'string',
                    ],
                    'renderJobId' => [
                        'type' => 'string',
                    ],
                    'revisionId' => [
                        'type' => [
                            'string',
                            'null',
                        ],
                    ],
                    'sha256' => [
                        'type' => [
                            'string',
                            'null',
                        ],
                    ],
                    'status' => [
                        'type' => 'string',
                    ],
                    'vaulterRef' => [
                        'type' => [
                            'string',
                            'null',
                        ],
                    ],
                ],
                'required' => [
                    'renderJobId',
                    'status',
                    'httpStatus',
                    'outputFormat',
                    'byteSize',
                    'maxOutputTokens',
                    'outboxEvents',
                ],
                'type' => 'object',
            ],
            'contract_hash' => 'jcs-sha256-v1:bf4f406a41f155b9080145bd7da5c3d62f2fd1f30725885a2269e9ffb6e6ce24',
        ],
    ],
    'routes' => [
        'rest' => [
            'GET /api/v1/collab/documents/{nodeId}/describe' => [
                'operation_id' => 'collab.documents.describe',
                'method' => 'GET',
                'path' => '/api/v1/collab/documents/{nodeId}/describe',
            ],
            'GET /api/v1/collab/documents/{nodeId}/excerpt' => [
                'operation_id' => 'collab.documents.read_excerpt',
                'method' => 'GET',
                'path' => '/api/v1/collab/documents/{nodeId}/excerpt',
            ],
            'GET /api/v1/collab/documents/{nodeId}/search' => [
                'operation_id' => 'collab.documents.search_content',
                'method' => 'GET',
                'path' => '/api/v1/collab/documents/{nodeId}/search',
            ],
            'GET /api/v1/collab/proposals/{proposalId}' => [
                'operation_id' => 'collab.proposals.get_status',
                'method' => 'GET',
                'path' => '/api/v1/collab/proposals/{proposalId}',
            ],
            'GET /api/v1/docs/{id}/comments' => [
                'operation_id' => 'collab.comments.index',
                'method' => 'GET',
                'path' => '/api/v1/docs/{id}/comments',
            ],
            'GET /api/v1/files/folders/{folderId}/nodes' => [
                'operation_id' => 'files.folders.list',
                'method' => 'GET',
                'path' => '/api/v1/files/folders/{folderId}/nodes',
            ],
            'GET /api/v1/files/nodes/search' => [
                'operation_id' => 'files.nodes.search',
                'method' => 'GET',
                'path' => '/api/v1/files/nodes/search',
            ],
            'GET /api/v1/files/nodes/{nodeId}' => [
                'operation_id' => 'files.nodes.get_meta',
                'method' => 'GET',
                'path' => '/api/v1/files/nodes/{nodeId}',
            ],
            'GET /api/v1/sheets/workbooks/{nodeId}' => [
                'operation_id' => 'sheets.workbooks.describe',
                'method' => 'GET',
                'path' => '/api/v1/sheets/workbooks/{nodeId}',
            ],
            'GET /api/v1/sheets/workbooks/{nodeId}/range' => [
                'operation_id' => 'sheets.ranges.read',
                'method' => 'GET',
                'path' => '/api/v1/sheets/workbooks/{nodeId}/range',
            ],
            'GET /api/v1/templates' => [
                'operation_id' => 'templates.templates.list',
                'method' => 'GET',
                'path' => '/api/v1/templates',
            ],
            'GET /api/v1/templates/{templateId}/variables' => [
                'operation_id' => 'templates.templates.describe_variables',
                'method' => 'GET',
                'path' => '/api/v1/templates/{templateId}/variables',
            ],
            'PATCH /api/v1/files/nodes/{nodeId}/grants' => [
                'operation_id' => 'files.nodes.update_grant',
                'method' => 'PATCH',
                'path' => '/api/v1/files/nodes/{nodeId}/grants',
            ],
            'POST /api/v1/collab/documents' => [
                'operation_id' => 'files.nodes.create_collab_document',
                'method' => 'POST',
                'path' => '/api/v1/collab/documents',
            ],
            'POST /api/v1/collab/proposals/{proposalId}/commit' => [
                'operation_id' => 'collab.proposals.commit',
                'method' => 'POST',
                'path' => '/api/v1/collab/proposals/{proposalId}/commit',
            ],
            'POST /api/v1/docs/{id}/comments' => [
                'operation_id' => 'collab.comments.store',
                'method' => 'POST',
                'path' => '/api/v1/docs/{id}/comments',
            ],
            'POST /api/v1/docs/{id}/suggestions' => [
                'operation_id' => 'collab.suggestions.store',
                'method' => 'POST',
                'path' => '/api/v1/docs/{id}/suggestions',
            ],
            'POST /api/v1/files/blobs/bind-pointer' => [
                'operation_id' => 'files.blobs.bind_pointer',
                'method' => 'POST',
                'path' => '/api/v1/files/blobs/bind-pointer',
            ],
            'POST /api/v1/files/drives/ensure-entity' => [
                'operation_id' => 'files.drives.ensure_entity_drive',
                'method' => 'POST',
                'path' => '/api/v1/files/drives/ensure-entity',
            ],
            'POST /api/v1/files/erasure-jobs' => [
                'operation_id' => 'files.nodes.request_erasure',
                'method' => 'POST',
                'path' => '/api/v1/files/erasure-jobs',
            ],
            'POST /api/v1/files/folders' => [
                'operation_id' => 'files.folders.create',
                'method' => 'POST',
                'path' => '/api/v1/files/folders',
            ],
            'POST /api/v1/files/legal-holds' => [
                'operation_id' => 'files.legal_hold.place',
                'method' => 'POST',
                'path' => '/api/v1/files/legal-holds',
            ],
            'POST /api/v1/files/legal-holds/{holdId}/release' => [
                'operation_id' => 'files.legal_hold.release',
                'method' => 'POST',
                'path' => '/api/v1/files/legal-holds/{holdId}/release',
            ],
            'POST /api/v1/files/nodes/{nodeId}/copy-to-entity-drive' => [
                'operation_id' => 'files.nodes.copy_to_entity_drive',
                'method' => 'POST',
                'path' => '/api/v1/files/nodes/{nodeId}/copy-to-entity-drive',
            ],
            'POST /api/v1/files/nodes/{nodeId}/move' => [
                'operation_id' => 'files.nodes.move',
                'method' => 'POST',
                'path' => '/api/v1/files/nodes/{nodeId}/move',
            ],
            'POST /api/v1/files/nodes/{nodeId}/promote' => [
                'operation_id' => 'files.nodes.promote_from_personal_drive',
                'method' => 'POST',
                'path' => '/api/v1/files/nodes/{nodeId}/promote',
            ],
            'POST /api/v1/files/uploads/sessions' => [
                'operation_id' => 'files.uploads.create_session',
                'method' => 'POST',
                'path' => '/api/v1/files/uploads/sessions',
            ],
            'POST /api/v1/sheets/workbooks' => [
                'operation_id' => 'files.nodes.create_univer_sheet',
                'method' => 'POST',
                'path' => '/api/v1/sheets/workbooks',
            ],
            'POST /api/v1/sheets/workbooks/{nodeId}/export-csv' => [
                'operation_id' => 'sheets.ranges.export_csv',
                'method' => 'POST',
                'path' => '/api/v1/sheets/workbooks/{nodeId}/export-csv',
            ],
            'POST /api/v1/sheets/workbooks/{nodeId}/proposals' => [
                'operation_id' => 'sheets.workbooks.apply_proposal',
                'method' => 'POST',
                'path' => '/api/v1/sheets/workbooks/{nodeId}/proposals',
            ],
            'POST /api/v1/templates/{templateId}/render' => [
                'operation_id' => 'templates.templates.render_from_entity',
                'method' => 'POST',
                'path' => '/api/v1/templates/{templateId}/render',
            ],
        ],
        'wire' => [
            'POST /internal/v1/collab/comments/add' => [
                'operation_id' => 'collab.comments.store',
                'method' => 'POST',
                'path' => '/internal/v1/collab/comments/add',
            ],
            'POST /internal/v1/collab/comments/list' => [
                'operation_id' => 'collab.comments.index',
                'method' => 'POST',
                'path' => '/internal/v1/collab/comments/list',
            ],
            'POST /internal/v1/collab/documents/describe' => [
                'operation_id' => 'collab.documents.describe',
                'method' => 'POST',
                'path' => '/internal/v1/collab/documents/describe',
            ],
            'POST /internal/v1/collab/documents/propose-edit' => [
                'operation_id' => 'collab.suggestions.store',
                'method' => 'POST',
                'path' => '/internal/v1/collab/documents/propose-edit',
            ],
            'POST /internal/v1/collab/documents/read-excerpt' => [
                'operation_id' => 'collab.documents.read_excerpt',
                'method' => 'POST',
                'path' => '/internal/v1/collab/documents/read-excerpt',
            ],
            'POST /internal/v1/collab/documents/search-content' => [
                'operation_id' => 'collab.documents.search_content',
                'method' => 'POST',
                'path' => '/internal/v1/collab/documents/search-content',
            ],
            'POST /internal/v1/collab/proposals/commit' => [
                'operation_id' => 'collab.proposals.commit',
                'method' => 'POST',
                'path' => '/internal/v1/collab/proposals/commit',
            ],
            'POST /internal/v1/collab/proposals/get-status' => [
                'operation_id' => 'collab.proposals.get_status',
                'method' => 'POST',
                'path' => '/internal/v1/collab/proposals/get-status',
            ],
            'POST /internal/v1/files/acl/evaluate-batch' => [
                'operation_id' => 'files.acl.evaluate_batch',
                'method' => 'POST',
                'path' => '/internal/v1/files/acl/evaluate-batch',
            ],
            'POST /internal/v1/files/blobs/bind-pointer' => [
                'operation_id' => 'files.blobs.bind_pointer',
                'method' => 'POST',
                'path' => '/internal/v1/files/blobs/bind-pointer',
            ],
            'POST /internal/v1/files/documents/apply-proposal' => [
                'operation_id' => 'files.documents.apply_proposal',
                'method' => 'POST',
                'path' => '/internal/v1/files/documents/apply-proposal',
            ],
            'POST /internal/v1/files/documents/get-read-snapshot' => [
                'operation_id' => 'files.documents.get_read_snapshot',
                'method' => 'POST',
                'path' => '/internal/v1/files/documents/get-read-snapshot',
            ],
            'POST /internal/v1/files/drives/ensure-entity-drive' => [
                'operation_id' => 'files.drives.ensure_entity_drive',
                'method' => 'POST',
                'path' => '/internal/v1/files/drives/ensure-entity-drive',
            ],
            'POST /internal/v1/files/entities/exists-batch' => [
                'operation_id' => 'files.entities.exists_batch',
                'method' => 'POST',
                'path' => '/internal/v1/files/entities/exists-batch',
            ],
            'POST /internal/v1/files/entities/get-summary-batch' => [
                'operation_id' => 'files.entities.get_summary_batch',
                'method' => 'POST',
                'path' => '/internal/v1/files/entities/get-summary-batch',
            ],
            'POST /internal/v1/files/entities/resolve-access-batch' => [
                'operation_id' => 'files.entities.resolve_access_batch',
                'method' => 'POST',
                'path' => '/internal/v1/files/entities/resolve-access-batch',
            ],
            'POST /internal/v1/files/folders/create' => [
                'operation_id' => 'files.folders.create',
                'method' => 'POST',
                'path' => '/internal/v1/files/folders/create',
            ],
            'POST /internal/v1/files/folders/list' => [
                'operation_id' => 'files.folders.list',
                'method' => 'POST',
                'path' => '/internal/v1/files/folders/list',
            ],
            'POST /internal/v1/files/legal-holds/place' => [
                'operation_id' => 'files.legal_hold.place',
                'method' => 'POST',
                'path' => '/internal/v1/files/legal-holds/place',
            ],
            'POST /internal/v1/files/legal-holds/release' => [
                'operation_id' => 'files.legal_hold.release',
                'method' => 'POST',
                'path' => '/internal/v1/files/legal-holds/release',
            ],
            'POST /internal/v1/files/nodes/copy-to-entity-drive' => [
                'operation_id' => 'files.nodes.copy_to_entity_drive',
                'method' => 'POST',
                'path' => '/internal/v1/files/nodes/copy-to-entity-drive',
            ],
            'POST /internal/v1/files/nodes/create-collab-document' => [
                'operation_id' => 'files.nodes.create_collab_document',
                'method' => 'POST',
                'path' => '/internal/v1/files/nodes/create-collab-document',
            ],
            'POST /internal/v1/files/nodes/create-univer-sheet' => [
                'operation_id' => 'files.nodes.create_univer_sheet',
                'method' => 'POST',
                'path' => '/internal/v1/files/nodes/create-univer-sheet',
            ],
            'POST /internal/v1/files/nodes/detach-pointers' => [
                'operation_id' => 'files.nodes.detach_pointers',
                'method' => 'POST',
                'path' => '/internal/v1/files/nodes/detach-pointers',
            ],
            'POST /internal/v1/files/nodes/get-meta' => [
                'operation_id' => 'files.nodes.get_meta',
                'method' => 'POST',
                'path' => '/internal/v1/files/nodes/get-meta',
            ],
            'POST /internal/v1/files/nodes/get-meta-batch' => [
                'operation_id' => 'files.nodes.get_meta_batch',
                'method' => 'POST',
                'path' => '/internal/v1/files/nodes/get-meta-batch',
            ],
            'POST /internal/v1/files/nodes/move' => [
                'operation_id' => 'files.nodes.move',
                'method' => 'POST',
                'path' => '/internal/v1/files/nodes/move',
            ],
            'POST /internal/v1/files/nodes/promote-from-personal-drive' => [
                'operation_id' => 'files.nodes.promote_from_personal_drive',
                'method' => 'POST',
                'path' => '/internal/v1/files/nodes/promote-from-personal-drive',
            ],
            'POST /internal/v1/files/nodes/request-erasure' => [
                'operation_id' => 'files.nodes.request_erasure',
                'method' => 'POST',
                'path' => '/internal/v1/files/nodes/request-erasure',
            ],
            'POST /internal/v1/files/nodes/search' => [
                'operation_id' => 'files.nodes.search',
                'method' => 'POST',
                'path' => '/internal/v1/files/nodes/search',
            ],
            'POST /internal/v1/files/nodes/update-grant' => [
                'operation_id' => 'files.nodes.update_grant',
                'method' => 'POST',
                'path' => '/internal/v1/files/nodes/update-grant',
            ],
            'POST /internal/v1/files/revisions/commit-rendered' => [
                'operation_id' => 'files.revisions.commit_rendered',
                'method' => 'POST',
                'path' => '/internal/v1/files/revisions/commit-rendered',
            ],
            'POST /internal/v1/files/templates/render-to-folder' => [
                'operation_id' => 'files.templates.render_to_folder',
                'method' => 'POST',
                'path' => '/internal/v1/files/templates/render-to-folder',
            ],
            'POST /internal/v1/files/uploads/create-session' => [
                'operation_id' => 'files.uploads.create_session',
                'method' => 'POST',
                'path' => '/internal/v1/files/uploads/create-session',
            ],
            'POST /internal/v1/sheets/ranges/export-csv' => [
                'operation_id' => 'sheets.ranges.export_csv',
                'method' => 'POST',
                'path' => '/internal/v1/sheets/ranges/export-csv',
            ],
            'POST /internal/v1/sheets/ranges/read' => [
                'operation_id' => 'sheets.ranges.read',
                'method' => 'POST',
                'path' => '/internal/v1/sheets/ranges/read',
            ],
            'POST /internal/v1/sheets/workbooks/apply-proposal' => [
                'operation_id' => 'sheets.workbooks.apply_proposal',
                'method' => 'POST',
                'path' => '/internal/v1/sheets/workbooks/apply-proposal',
            ],
            'POST /internal/v1/sheets/workbooks/describe' => [
                'operation_id' => 'sheets.workbooks.describe',
                'method' => 'POST',
                'path' => '/internal/v1/sheets/workbooks/describe',
            ],
            'POST /internal/v1/templates/templates/describe-variables' => [
                'operation_id' => 'templates.templates.describe_variables',
                'method' => 'POST',
                'path' => '/internal/v1/templates/templates/describe-variables',
            ],
            'POST /internal/v1/templates/templates/list' => [
                'operation_id' => 'templates.templates.list',
                'method' => 'POST',
                'path' => '/internal/v1/templates/templates/list',
            ],
            'POST /internal/v1/templates/templates/render-from-entity' => [
                'operation_id' => 'templates.templates.render_from_entity',
                'method' => 'POST',
                'path' => '/internal/v1/templates/templates/render-from-entity',
            ],
        ],
        'mcp' => [
            'files_create_folder' => [
                'operation_id' => 'files.folders.create',
                'name' => 'files_create_folder',
            ],
            'files_ensure_entity_drive' => [
                'operation_id' => 'files.drives.ensure_entity_drive',
                'name' => 'files_ensure_entity_drive',
            ],
            'files_get_node_meta' => [
                'operation_id' => 'files.nodes.get_meta',
                'name' => 'files_get_node_meta',
            ],
            'files_list_folder' => [
                'operation_id' => 'files.folders.list',
                'name' => 'files_list_folder',
            ],
            'files_move_node' => [
                'operation_id' => 'files.nodes.move',
                'name' => 'files_move_node',
            ],
            'files_place_legal_hold' => [
                'operation_id' => 'files.legal_hold.place',
                'name' => 'files_place_legal_hold',
            ],
            'files_promote_from_personal_drive' => [
                'operation_id' => 'files.nodes.promote_from_personal_drive',
                'name' => 'files_promote_from_personal_drive',
            ],
            'files_release_legal_hold' => [
                'operation_id' => 'files.legal_hold.release',
                'name' => 'files_release_legal_hold',
            ],
            'files_search_nodes' => [
                'operation_id' => 'files.nodes.search',
                'name' => 'files_search_nodes',
            ],
            'files_update_node_grant' => [
                'operation_id' => 'files.nodes.update_grant',
                'name' => 'files_update_node_grant',
            ],
            'office_add_comment' => [
                'operation_id' => 'collab.comments.store',
                'name' => 'office_add_comment',
            ],
            'office_commit_document_proposal' => [
                'operation_id' => 'collab.proposals.commit',
                'name' => 'office_commit_document_proposal',
            ],
            'office_describe_document' => [
                'operation_id' => 'collab.documents.describe',
                'name' => 'office_describe_document',
            ],
            'office_get_proposal_status' => [
                'operation_id' => 'collab.proposals.get_status',
                'name' => 'office_get_proposal_status',
            ],
            'office_list_comments' => [
                'operation_id' => 'collab.comments.index',
                'name' => 'office_list_comments',
            ],
            'office_propose_document_edit' => [
                'operation_id' => 'collab.suggestions.store',
                'name' => 'office_propose_document_edit',
            ],
            'office_read_document_excerpt' => [
                'operation_id' => 'collab.documents.read_excerpt',
                'name' => 'office_read_document_excerpt',
            ],
            'office_search_content' => [
                'operation_id' => 'collab.documents.search_content',
                'name' => 'office_search_content',
            ],
            'sheets_describe_workbook' => [
                'operation_id' => 'sheets.workbooks.describe',
                'name' => 'sheets_describe_workbook',
            ],
            'sheets_export_range_csv' => [
                'operation_id' => 'sheets.ranges.export_csv',
                'name' => 'sheets_export_range_csv',
            ],
            'sheets_propose_formula_or_values' => [
                'operation_id' => 'sheets.workbooks.apply_proposal',
                'name' => 'sheets_propose_formula_or_values',
            ],
            'sheets_read_sheet_range' => [
                'operation_id' => 'sheets.ranges.read',
                'name' => 'sheets_read_sheet_range',
            ],
            'templates_describe_template_variables' => [
                'operation_id' => 'templates.templates.describe_variables',
                'name' => 'templates_describe_template_variables',
            ],
            'templates_list_templates' => [
                'operation_id' => 'templates.templates.list',
                'name' => 'templates_list_templates',
            ],
            'templates_render_template_from_entity' => [
                'operation_id' => 'templates.templates.render_from_entity',
                'name' => 'templates_render_template_from_entity',
            ],
        ],
    ],
    'permissions' => [],
];
