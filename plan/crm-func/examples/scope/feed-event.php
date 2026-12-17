<?php

declare(strict_types=1);

use FlexChassis\Kernel\Scope\{SchemaSearchPath, ScopeContext, ScopeMode, TenantBindingExpectation};
use FlexChassis\Outbox\Writer\OutboxWriter;
use FlexCrm\Modules\Feed\Contracts\FeedPost;
use FlexCrm\Modules\Feed\Domain\FeedAccess;

// Isolated contract check. No app boot, database, network or outbox write.
$root = dirname(__DIR__, 4);
$loader = require $root.'/tools/vendor/autoload.php';
$loader->addPsr4('FlexCrm\\Modules\\Feed\\', $root.'/modules/feed/Feed/src/');
$account = '90000000-0000-7000-8000-000000000001';
$company = '10000000-0000-7000-8000-000000000001';
$incarnation = '09000000-0000-7000-8000-000000000002';
$actor = '20000000-0000-7000-8000-000000000001';
$role = '30000000-0000-7000-8000-000000000001';
$writer = new OutboxWriter(rejectFloats: true);
$results = [];
foreach ([
    ['company.feed', $company, null],
    ['dept.feed', '62000000-0000-7000-8000-000000000007', 'd_62000000000070008000000000000007'],
    ['group.feed', '62000000-0000-7000-8000-000000000008', null],
    ['holding.feed', $account, null],
] as $i => [$surface, $target, $path]) {
    $holding = $surface === 'holding.feed';
    $scope = new ScopeContext(
        gucPrefix: 'flexcrm', accountId: $account, incarnation: $incarnation, scopeId: $company,
        scopeMode: $holding ? ScopeMode::HoldingAll : ScopeMode::Scoped, visibleScopeIds: [$company],
        actorId: $actor, activeRoleId: $role, searchPath: SchemaSearchPath::from(['feed', 'integration', 'pg_temp']),
        scopeGucNoun: 'company', binding: new TenantBindingExpectation('account:'.$account, $incarnation, str_repeat('a', 32)),
    );
    $access = new FeedAccess($scope, $holding ? ['soc.post.publish_holding'] : []);
    $post = new FeedPost('62000000-0000-7000-8000-00000000000'.($i + 1), 'post', 'Test', null, $surface, $target, $path, false);
    $before = $scope->identityKey();
    $recipient = $post->company($access);
    $event = $writer->buildEnvelope(
        eventId: '62000000-0000-7000-8000-00000000001'.$i, eventType: 'soc.post.published',
        producerCell: 'feed', routingScope: 'intra_account', accountId: $scope->accountId,
        scopeId: $recipient, originScopeType: $recipient === null ? 'account' : 'company',
        originScopeId: $recipient ?? $scope->accountId, actorType: 'human', actorId: $scope->actorId,
        activeRoleId: $scope->activeRoleId, orderingKey: 'soc:post:'.$post->id, orderingSeq: 1, revision: 1,
        traceparent: '00-aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa-bbbbbbbbbbbbbbbb-00',
        payload: ['post_id' => $post->id, 'kind' => 'post', 'requires_ack' => false, 'is_mandatory_immediate' => false],
    )->toArray();
    if ($scope->identityKey() !== $before || $scope->gucNames()['scope_id'] !== 'flexcrm.company_id'
        || $access->companyId() !== $company || $event['account_id'] !== $account
        || !array_key_exists('scope_id', $event) || $event['scope_id'] !== ($holding ? null : $company)
        || $event['origin_scope_type'] !== ($holding ? 'account' : 'company')
        || $event['origin_scope_id'] !== ($holding ? $account : $company)
        || $event['actor_id'] !== $actor || $event['active_role_id'] !== $role) {
        throw new RuntimeException('Scope mismatch for '.$surface);
    }
    $results[$surface] = [
        'active_company' => $access->companyId(),
        'event_scope' => $event['scope_id'],
        'event_origin' => [$event['origin_scope_type'], $event['origin_scope_id']],
    ];
}
echo json_encode(['php' => PHP_VERSION, 'layers' => 'FeedAccess + FeedPost + OutboxWriter::buildEnvelope only',
    'results' => $results], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), PHP_EOL;
