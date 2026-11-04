<?php

declare(strict_types=1);

namespace Beziworld\Gls\Data;

/**
 * Decoded binary document returned by ADE: labels, a pickup receipt or a proof of delivery.
 *
 * The content is already decoded from base64. The format is the ADE mode
 * the document was requested with (for example "roll_160x100_pdf" or
 * "condensed"). The parcel number is set for documents that belong to a
 * single parcel (labels returned per parcel and proofs of delivery).
 */
final readonly class Document
{
    public function __construct(
        public string $content,
        public string $format,
        public ?string $number = null,
    ) {}

    /**
     * Decodes a base64 payload; an invalid payload yields an empty document.
     */
    public static function fromBase64(string $payload, string $format, ?string $number = null): self
    {
        $decoded = base64_decode((string) preg_replace('/\s+/', '', $payload), true);

        return new self($decoded !== false ? $decoded : '', $format, $number);
    }

    /**
     * MIME type derived from the mode: PDF for the A4, roll PDF and receipt modes, ZPL or DPL for thermal printers.
     */
    public function mimeType(): string
    {
        return match (true) {
            str_contains($this->format, 'zebra') => 'application/x-zpl',
            str_contains($this->format, 'datamax') => 'application/x-dpl',
            default => 'application/pdf',
        };
    }

    public function extension(): string
    {
        return match ($this->mimeType()) {
            'application/x-zpl' => 'zpl',
            'application/x-dpl' => 'dpl',
            default => 'pdf',
        };
    }

    public function isEmpty(): bool
    {
        return $this->content === '';
    }
}
