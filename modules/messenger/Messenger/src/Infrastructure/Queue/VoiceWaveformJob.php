<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Infrastructure\Queue;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Kernel\Scope\TenantBindingExpectation;
use FlexChassis\Runtime\ConnectionHygiene;
use FlexCrm\Modules\Messenger\Application\Ports\AttachmentRepository;
use FlexCrm\Modules\Messenger\Application\Ports\MessengerTransaction;
use FlexCrm\Modules\Messenger\Application\Ports\VaulterMediaAuthority;
use FlexCrm\Modules\Messenger\Domain\VaulterPointer;
use FlexCrm\Modules\Messenger\Infrastructure\Media\VoiceWaveformExtractor;
use RuntimeException;

final readonly class VoiceWaveformJob
{
    public const string TYPE = 'comms.messenger.voice-waveform';

    public function __construct(
        private MessengerTransaction $transactions,
        private AttachmentRepository $attachments,
        private VaulterMediaAuthority $custody,
        private VoiceWaveformExtractor $extractor,
        private ConnectionHygiene $hygiene,
    ) {}

    /** @param array<string, bool|int|string|null> $payload */
    public function handle(array $payload): void
    {
        if (PHP_SAPI !== 'cli' || !in_array(config('database.connections.pgsql.username'), ['messenger_worker', 'comms_social_worker'], true)) {
            throw new RuntimeException('Voice waveforms require the Comms worker.');
        }
        $this->hygiene->assertIdle();

        $scope = new ScopeContext(
            'flexcrm', self::field($payload, 'account_id'), self::field($payload, 'incarnation'), null,
            ScopeMode::System, [], null, null, SchemaSearchPath::from(['comms', 'ext', 'pg_temp']),
            scopeGucNoun: 'company', binding: new TenantBindingExpectation(
                self::field($payload, 'resource_ref'), self::field($payload, 'incarnation'), self::field($payload, 'recovery_generation'),
            ),
        );
        $id = self::field($payload, 'attachment_id');
        $pointer = $this->transactions->run($scope, fn () => $this->attachments->pendingVoice($id));
        if ($pointer === null) {
            return;
        }

        $source = $this->custody->openVoice($scope, $pointer);
        $file = tmpfile();
        try {
            if ($file === false || !is_resource($source)) {
                throw new RuntimeException('Vaulter voice stream is unavailable.');
            }

            $size = stream_copy_to_stream($source, $file, 25 * 1024 * 1024 + 1);
            $path = stream_get_meta_data($file)['uri'];
            if (!is_int($size) || $size < 1 || $size > 25 * 1024 * 1024
                || hash_file('sha256', $path) !== VaulterPointer::parse($pointer)->blobRef) {
                throw new RuntimeException('Vaulter voice stream failed integrity validation.');
            }
            $peaks = $this->extractor->extract($path);
        } catch (DomainProblem $problem) {
            if ($problem->errorCode !== 'messenger.invalid_voice_recording') {
                throw $problem;
            }
            $this->transactions->run($scope, fn () => $this->attachments->rejectVoice($id));

            return;
        } finally {
            if (is_resource($source)) {
                fclose($source);
            }
            if (is_resource($file)) {
                fclose($file);
            }
        }

        $this->transactions->run($scope, fn () => $this->attachments->saveWaveform($id, $peaks));
    }

    /** @param array<string, bool|int|string|null> $payload */
    private static function field(array $payload, string $key): string
    {
        $value = $payload[$key] ?? null;

        return is_string($value) && $value !== '' ? $value : throw new RuntimeException('Invalid voice worker envelope.');
    }
}
