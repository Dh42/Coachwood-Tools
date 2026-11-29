<?php

namespace App\Amazon\Ingestion;

/**
 * What came back. `ok` has the document's content, unchanged (decompressed
 * where Amazon gzipped it). `empty` means Amazon finished without a
 * document; `failed` means the request failed, timed out or ended FATAL.
 * Neither of those is ever read as zero (spec 6.1).
 */
final class FetchResult
{
    /** @param  array<string, mixed>  $sent  the request as sent, for the ledger */
    private function __construct(
        public readonly string $status,
        public readonly ?string $content = null,
        public readonly ?string $amazonRequestId = null,
        public readonly ?string $documentId = null,
        public readonly ?string $errorCode = null,
        public readonly ?string $errorMessage = null,
        public readonly array $sent = [],
    ) {}

    public static function ok(string $content, ?string $amazonRequestId = null, ?string $documentId = null, array $sent = []): self
    {
        return new self('ok', $content, $amazonRequestId, $documentId, sent: $sent);
    }

    public static function empty(?string $amazonRequestId = null, string $reason = 'Amazon finished without a document.', array $sent = []): self
    {
        return new self('empty', amazonRequestId: $amazonRequestId, errorCode: 'no_document', errorMessage: $reason, sent: $sent);
    }

    public static function failed(string $code, string $message, ?string $amazonRequestId = null, array $sent = []): self
    {
        return new self('failed', amazonRequestId: $amazonRequestId, errorCode: $code, errorMessage: $message, sent: $sent);
    }
}
