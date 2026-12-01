<?php

declare(strict_types=1);

namespace FlexCrm\Modules\KnowledgeRag\Infrastructure\Ingestion;

use FlexChassis\Runtime\ConnectionHygiene;
use FlexCrm\Modules\KnowledgeRag\Domain\IngestQueue;
use Illuminate\Http\Client\Factory;
use RuntimeException;

final readonly class DoclingClient
{
    public function __construct(private ConnectionHygiene $hygiene, private Factory $http, private OcrSlots $slots) {}

    /** @return array{text: string, taint_flags: list<string>}|null Null asks the scheduler to defer this account. */
    public function extract(string $account, string $pdf, int $pages): ?array
    {
        $this->hygiene->assertIdle();
        $url = (string) config('knowkit.ocr_worker.endpoint');
        if ($url === '' || IngestQueue::forDocument('application/pdf', strlen($pdf), $pages) !== IngestQueue::Ocr) {
            throw new RuntimeException('Docling requires a PDF within the online OCR limits.');
        }
        $slot = $this->slots->acquire($account);
        if ($slot === null) {
            return null;
        }

        // A transport failure leaves the slot held until the remote operation is reconciled.
        $reply = $this->http->connectTimeout(2)->timeout(min(2400, 60 + 23 * $pages))->withoutRedirecting()
            ->withHeaders(['X-Operation-Id' => $slot])->attach('file', $pdf, 'input.pdf', ['Content-Type' => 'application/pdf'])
            ->acceptJson()->post(rtrim($url, '/').'/extract');
        if ($reply->header('X-Operation-State') !== 'terminal') {
            throw new RuntimeException('Docling did not confirm a terminal operation.');
        }
        $this->slots->release($account, $slot);
        $text = $reply->throw()->json('text');
        $flags = $reply->json('taint_flags');
        if ($reply->json('phantom_lint_applied') !== true || !is_string($text) || !is_array($flags)
            || array_diff($flags, ['hidden_text_detected']) !== []) {
            throw new RuntimeException('Docling did not confirm sanitized output.');
        }

        return ['text' => $text, 'taint_flags' => array_values($flags)];
    }
}
