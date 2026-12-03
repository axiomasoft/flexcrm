<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Conversation\Actions;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexCrm\Modules\Access\Contracts\AccessPipeline;
use FlexCrm\Modules\Sales\Application\Stage\Actions\CreateSalesRecordAction;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;
use FlexCrm\Modules\Sales\Domain\Stage\SalesEntity;
use Illuminate\Database\Query\Builder;

final readonly class ConvertConversationAction
{
    public function __construct(
        private ScopedDatabasePort $database,
        private AccessPipeline $access,
        private CreateSalesRecordAction $requests,
    ) {}

    public function execute(string $id, int $version, string $subject, array $command): array
    {
        $row = $this->database->run(fn () => $this->conversation($id)->first()) ?? throw self::missing();
        $facts = ['company_id' => $row->company_id, 'owner_id' => $row->assigned_user_id, 'department_id' => $row->queue_department_id];
        $grant = $this->access->prepare('crm.conversation.edit', [], input: [], resource: $facts);
        $key = 'inbox:'.hash('sha256', $grant->actorId.':'.$grant->activeRoleId.':'.$command['key']);

        return $this->requests->execute(SalesEntity::Request, ['subject' => $subject, 'intake_channel' => $row->channel_type],
            $key, $command['hash'], fn (): array => $this->access->execute($grant, function () use ($id, $version, $facts, $row): array {
                $conversation = $this->conversation($id);
                $current = (clone $conversation)->lock('FOR UPDATE NOWAIT')->first() ?? throw self::missing();
                if ($current->version !== $version || $current->status !== 'assigned'
                    || $current->assigned_user_id !== $facts['owner_id'] || $current->queue_department_id !== $facts['department_id']
                    || $current->channel_type !== $row->channel_type) {
                    throw SalesProblems::fromCode('occ_version_drift', 409, 'The conversation changed. Refresh and retry.');
                }
                $db = $this->database->connection();
                $conversation->update(['status' => 'linked', 'version' => $db->raw('version + 1'),
                    'updated_at' => $db->raw('pg_catalog.clock_timestamp()')]);

                return ['conversation_id' => $id];
            }));
    }

    private function conversation(string $id): Builder
    {
        return $this->database->connection()->table('crm.crm_conversations')->useWritePdo()
            ->where(['company_id' => $this->database->scope()->scopeId, 'id' => $id]);
    }

    private static function missing(): DomainProblem
    {
        return SalesProblems::fromCode('resource_not_found', 404, 'The conversation is unavailable.');
    }
}
