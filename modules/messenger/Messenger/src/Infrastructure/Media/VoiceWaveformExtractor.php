<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Infrastructure\Media;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use Symfony\Component\Process\Process;

final class VoiceWaveformExtractor
{
    /** @return list<int> */
    public function extract(string $path): array
    {
        $probe = new Process([
            'ffprobe', '-v', 'error', '-protocol_whitelist', 'file', '-format_whitelist',
            'ogg,wav,mp3,flac,matroska,webm,mov,mp4,m4a,3gp,3g2,mj2',
            '-show_entries', 'stream=codec_type:format=duration', '-of', 'json', $path,
        ], timeout: 10);
        $probe->mustRun();
        $meta = json_decode($probe->getOutput(), true, 8, JSON_THROW_ON_ERROR);
        $streams = $meta['streams'] ?? [];
        $duration = $meta['format']['duration'] ?? null;
        if (count($streams) !== 1 || ($streams[0]['codec_type'] ?? null) !== 'audio'
            || !is_numeric($duration) || (float) $duration < 0.2 || (float) $duration > 300.0) {
            throw new DomainProblem(ProblemCategory::Validation, 'messenger.invalid_voice_recording', 'Voice recording duration or stream layout is invalid.', legacyCode: 'invalid_voice_recording');
        }

        $decode = new Process([
            'ffmpeg', '-v', 'error', '-nostdin', '-protocol_whitelist', 'file', '-format_whitelist',
            'ogg,wav,mp3,flac,matroska,webm,mov,mp4,m4a,3gp,3g2,mj2',
            '-i', $path, '-map', '0:a:0', '-t', '300.001', '-ac', '1', '-ar', '8000', '-f', 's16le', 'pipe:1',
        ], timeout: 30);
        $decode->mustRun();
        $pcm = $decode->getOutput();
        $sampleCount = intdiv(strlen($pcm), 2);
        if ($sampleCount < 1600 || $sampleCount > 2_400_000 || strlen($pcm) % 2 !== 0) {
            throw new DomainProblem(ProblemCategory::Validation, 'messenger.invalid_voice_recording', 'Voice recording duration or stream layout is invalid.', legacyCode: 'invalid_voice_recording');
        }

        $peaks = array_fill(0, 64, 0);
        for ($index = 0; $index < $sampleCount; $index++) {
            $offset = $index * 2;
            $sample = ord($pcm[$offset]) | ord($pcm[$offset + 1]) << 8;
            $amplitude = abs($sample > 32767 ? $sample - 65536 : $sample);
            $bucket = intdiv($index * 64, $sampleCount);
            $peaks[$bucket] = max($peaks[$bucket], intdiv(100 * $amplitude + 16384, 32768));
        }

        return $peaks;
    }
}
