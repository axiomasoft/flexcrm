<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Infrastructure\Repositories;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class AttachmentIntentSchema
{
    public static function create(): void
    {
        Schema::create('messenger.msg_attachment_intents', static function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('company_id')->nullable();
            $table->uuid('channel_id');
            $table->uuid('message_id');
            $table->uuid('actor_id');
            $table->string('sha256', 64);
            $table->string('mime', 127);
            $table->bigInteger('size_bytes');
            $table->boolean('is_voice');
            $table->string('state', 16);
            $table->uuid('lease_token')->nullable();
            $table->timestampTz('lease_expires_at', 6)->nullable();
            $table->text('pointer')->nullable();
            $table->string('scan_definitions', 64)->nullable();
            $table->jsonb('waveform')->nullable();
            $table->boolean('voice_validation_failed')->default(false);
            $table->foreign('channel_id')->references('chatom_channel_id')->on('messenger.msg_channel_scopes')->restrictOnDelete();
            $table->index(['channel_id', 'state']);
        });
        DB::unprepared(<<<'SQL'
            ALTER TABLE messenger.msg_attachment_intents
                ADD CHECK (state IN ('submitting', 'uncertain', 'clean', 'quarantined')),
                ADD CHECK (size_bytes BETWEEN 1 AND CASE WHEN is_voice THEN 26214400 ELSE 104857600 END),
                ADD CHECK (sha256 ~ '^[0-9a-f]{64}$'),
                ADD CHECK (pointer IS NULL OR pointer ~ '^vaulter:[0-9a-f-]{36}:[0-9a-f-]{36}:[0-9a-f]{64}$'),
                ADD CHECK ((state IN ('clean', 'quarantined')) = (pointer IS NOT NULL AND scan_definitions IS NOT NULL)),
                ADD CHECK ((state = 'submitting') = (lease_token IS NOT NULL AND lease_expires_at IS NOT NULL)),
                ADD CHECK (waveform IS NULL OR (is_voice AND state = 'clean' AND jsonb_array_length(waveform) = 64))
            SQL);
    }
}
