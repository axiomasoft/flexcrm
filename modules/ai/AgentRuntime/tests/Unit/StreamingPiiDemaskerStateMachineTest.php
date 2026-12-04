<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Tests\Unit;

use FlexCrm\Modules\AgentRuntime\Infrastructure\StreamingPiiDemasker;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class StreamingPiiDemaskerStateMachineTest extends TestCase
{
    #[Test]
    public function reassemblesTokensAcrossOneTwoThreeAndSevenByteChunkBoundariesWithoutStallingBrackets(): void
    {
        $resolver = static function (string $category, string $shortId, ?string $case): ?string {
            if ($category === 'PERSON' && $shortId === 'p042') {
                return match ($case) {
                    'dat' => 'Иванову Ивану Ивановичу',
                    'gen' => 'Иванова Ивана Ивановича',
                    'ins' => 'Ивановым Иваном Ивановичем',
                    default => 'Иванов Иван Иванович',
                };
            }
            if ($category === 'PHONE' && $shortId === 't001234') {
                return '+79991234567';
            }
            if ($category === 'EMAIL' && $shortId === 'e005678') {
                return 'ivan.ivanov@example.ru';
            }

            return null;
        };

        $wireStream = 'Договор [№12] направлен [[PII:PERSON:p042:dat]] (тел. [[PII:PHONE:t001234]], email [[PII:EMAIL:e005678]]), копия [№12].';
        $expected = 'Договор [№12] направлен Иванову Ивану Ивановичу (тел. +79991234567, email ivan.ivanov@example.ru), копия [№12].';

        foreach ([1, 2, 3, 7] as $chunkSize) {
            $demasker = new StreamingPiiDemasker($resolver);
            $reconstructed = '';

            foreach (str_split($wireStream, $chunkSize) as $chunk) {
                $reconstructed .= $demasker->feed($chunk);
                self::assertLessThanOrEqual(
                    StreamingPiiDemasker::MAX_TOKEN_BYTES,
                    $demasker->bufferedBytes(),
                    "tailBuffer exceeded MAX_TOKEN_BYTES=48 at chunkSize={$chunkSize}",
                );
            }
            $reconstructed .= $demasker->flush();

            self::assertSame($expected, $reconstructed, "Failed exact demasking at chunkSize={$chunkSize}");
            self::assertSame(0, $demasker->bufferedBytes());
            self::assertSame(3, $demasker->stats()['resolved']);
            self::assertSame(0, $demasker->stats()['failed_closed']);
        }
    }

    #[Test]
    public function flushesOrdinaryBracketsImmediatelyWithoutBufferingDelay(): void
    {
        $demasker = new StreamingPiiDemasker(static fn (): ?string => null);

        // `[№12]` must be emitted immediately on the very same feed() call with 0 bytes left buffered
        $out1 = $demasker->feed('Счёт [№12] от 04.12.2026');
        self::assertSame('Счёт [№12] от 04.12.2026', $out1);
        self::assertSame(0, $demasker->bufferedBytes());

        // Non-PII double brackets `[[note]]` flush immediately upon encountering `n`
        $out2 = $demasker->feed(' [[note]] ');
        self::assertSame(' [[note]] ', $out2);
        self::assertSame(0, $demasker->bufferedBytes());

        // Single trailing `[` holds only 1 byte, then flushes immediately when `№12]` arrives next
        self::assertSame('Пункт ', $demasker->feed('Пункт ['));
        self::assertSame(1, $demasker->bufferedBytes());
        self::assertSame('[№12] готов', $demasker->feed('№12] готов'));
        self::assertSame(0, $demasker->bufferedBytes());
    }

    #[Test]
    public function handlesOversizedMalformedTokensNestedLeadingBracketsAndFailClosedUnknownTokens(): void
    {
        $demasker = new StreamingPiiDemasker(
            tokenResolver: static fn (string $cat, string $id, ?string $case): ?string => ($cat === 'PERSON' && $id === 'p042' && $case === 'dat')
                ? 'Иванову Ивану Ивановичу'
                : null,
            fallbackPlaceholder: '[PII_REDACTED]',
        );

        // 1. Extra `[` directly before valid token `[[[PII:PERSON:p042:dat]]`
        $nested = $demasker->feed('[[[PII:PERSON:p042:dat]]').$demasker->flush();
        self::assertSame('[Иванову Ивану Ивановичу', $nested);

        // 2. Oversized fake token > 48 bytes flushes safely without exceeding MAX_TOKEN_BYTES=48
        $oversized = '[[PII:PERSON:p'.str_repeat('1', 60).']]';
        $demasker->reset();
        $out = '';
        foreach (str_split($oversized, 5) as $chunk) {
            $out .= $demasker->feed($chunk);
            self::assertLessThanOrEqual(StreamingPiiDemasker::MAX_TOKEN_BYTES, $demasker->bufferedBytes());
        }
        $out .= $demasker->flush();
        self::assertSame($oversized, $out);

        // 3. Unknown or AEAD-failed token resolves fail-closed to fallback placeholder
        $demasker->reset();
        $unknown = $demasker->feed('Кому: [[PII:PERSON:p999999:dat]]').$demasker->flush();
        self::assertSame('Кому: [PII_REDACTED]', $unknown);
        self::assertSame(1, $demasker->stats()['failed_closed']);

        // 4. Incomplete prefix at EOF flushes verbatim on finish()
        $demasker->reset();
        self::assertSame('Конец ', $demasker->push('Конец [[PI'));
        self::assertSame('[[PI', $demasker->finish());
    }
}
