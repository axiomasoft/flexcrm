<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('sync_command_ledger')) {
            Schema::create('sync_command_ledger', static function (Blueprint $table): void {
                $table->string('installation');
                $table->string('tenant');
                $table->string('actor');
                $table->string('client_binding');
                $table->string('operation_id');
                $table->string('action');
                $table->string('payload_digest');
                $table->string('base_remote_revision')->nullable();
                $table->string('upload_handle')->nullable();
                $table->string('status');
                $table->string('owner_revision')->nullable();
                $table->string('error_code')->nullable();
                $table->string('recorded_at');
                $table->string('expires_at');

                $table->primary(
                    ['installation', 'tenant', 'actor', 'client_binding', 'operation_id'],
                    'sync_command_ledger_scope_pk',
                );
                $table->index(['expires_at'], 'sync_command_ledger_expires_idx');
            });
        }

        if (!Schema::hasTable('sync_merge_plans')) {
            Schema::create('sync_merge_plans', static function (Blueprint $table): void {
                $table->string('plan_id')->primary();
                $table->string('tenant');
                $table->string('actor');
                $table->string('client_binding');
                $table->string('document_id');
                $table->string('base_revision_id');
                $table->string('local_revision_id');
                $table->string('expected_remote_revision_id');
                $table->string('digest');
                $table->string('rules_version');
                $table->string('mode');
                $table->json('conflict_ids');
                $table->string('state');
                $table->string('merged_revision_id')->nullable();
                $table->string('operation_id')->nullable();
                $table->string('created_at');
                $table->string('expires_at');
                $table->string('committed_at')->nullable();

                $table->index(['tenant', 'actor', 'client_binding'], 'sync_merge_plans_scope_idx');
                $table->index(['document_id', 'state'], 'sync_merge_plans_doc_state_idx');
                $table->index(['expires_at'], 'sync_merge_plans_expires_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('sync_merge_plans');
        Schema::dropIfExists('sync_command_ledger');
    }
};
