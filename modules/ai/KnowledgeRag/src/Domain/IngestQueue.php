<?php

declare(strict_types=1);

namespace FlexCrm\Modules\KnowledgeRag\Domain;

use InvalidArgumentException;

enum IngestQueue: string
{
    case Fast = 'rag-ingest-fast';
    case Ocr = 'rag-ingest-ocr';
    case Bulk = 'rag-ingest-bulk';

    public const int MAX_BYTES = 20_971_520;
    public const int MAX_PAGES = 100;

    public static function forDocument(string $mime, int $bytes, int $pages = 0): self
    {
        if ($bytes < 1 || $bytes > self::MAX_BYTES) {
            throw new InvalidArgumentException('Document exceeds the ingestion size limit.');
        }
        return match ($mime) {
            'text/plain', 'text/markdown', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => self::Fast,
            'application/pdf' => match (true) {
                $pages < 1 => throw new InvalidArgumentException('PDF ingestion requires a verified page count.'),
                $pages <= self::MAX_PAGES => self::Ocr,
                default => self::Bulk,
            },
            default => throw new InvalidArgumentException('Unsupported ingestion media type.'),
        };
    }
}
