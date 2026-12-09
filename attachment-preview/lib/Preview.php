<?php
/** attachment-preview — pure helpers (no Tachyon dependency, unit-tested). */
declare(strict_types=1);
namespace AttachmentPreview;

final class Preview
{
    /** Extensions handed to Gotenberg (LibreOffice) when conversion is enabled. */
    public static function defaultExtensions(): array
    {
        return ['doc', 'docx', 'dot', 'dotx', 'odt', 'ott', 'rtf', 'wps',
            'xls', 'xlsx', 'xlsm', 'ods', 'ots', 'csv', 'tsv',
            'ppt', 'pptx', 'pps', 'ppsx', 'odp', 'otp',
            'odg', 'vsd', 'vsdx', 'pub', 'epub', 'xps', 'html', 'htm', 'md'];
    }

    /** Admin setting (space/comma/newline separated, any case) → lowercase list; empty → defaults. */
    public static function convertibleExtensions(?string $setting): array
    {
        $list = \preg_split('/[\s,;]+/', \strtolower(\trim((string) $setting))) ?: [];
        $list = \array_values(\array_unique(\array_filter($list, fn($e) => '' !== $e && \preg_match('/^[a-z0-9]{1,10}$/', $e))));
        return $list ?: self::defaultExtensions();
    }

    /**
     * Which renderer handles an attachment. $fileType = core FileType string (image, pdf, audio, video, text, code,
     * eml, word, spreadsheet, presentation, unknown…); $ext = final extension, lowercase, '' if none.
     * For `pdf` and `conversion` only the final extension decides: the core fileType comes from the sender's
     * Content-Type, so "invoice.pdf.exe" sent as application/pdf (or a .exe sent as a Word type) gets `none`.
     */
    public static function rendererFor(string $fileType, string $ext, array $convertible, bool $gotenberg): string
    {
        $ext = \strtolower($ext);
        if ('image' === $fileType) { return 'image'; }
        if ('pdf' === $ext) { return 'pdf'; }
        if ('audio' === $fileType || 'video' === $fileType) { return 'media'; }
        if (\in_array($fileType, ['text', 'code', 'eml'], true)) { return 'text'; }
        if ($gotenberg && '' !== $ext && \in_array($ext, $convertible, true)) { return 'conversion'; }
        return 'none';
    }

    /**
     * HTTP status for a failed conversion: 503 when Gotenberg could not be reached (name not resolved, connection
     * refused, or timeout before any connection), 502 otherwise (HTTP error from Gotenberg, bad PDF, slow conversion).
     */
    public static function convertFailureStatus(int $curlErrno, float $connectTime): int
    {
        if (\in_array($curlErrno, [CURLE_COULDNT_RESOLVE_HOST, CURLE_COULDNT_CONNECT], true)) { return 503; }
        if (CURLE_OPERATION_TIMEDOUT === $curlErrno && $connectTime <= 0.0) { return 503; }
        return 502;
    }

    public static function cacheKey(string $rawKey): string
    {
        return \sha1($rawKey);
    }

    /** Vendored pdf.js file allowed at ?/AttachmentPreview/pdfjs/<version>/<file>, or null (whitelist, no path). */
    public static function pdfJsFile(string $name): ?string
    {
        return \in_array($name, ['pdf.min.mjs', 'pdf.worker.min.mjs'], true) ? $name : null;
    }

    /**
     * What a preview key points at: 'imap' = a part of a stored message (folder + uid, the core's AttachmentModel key),
     * 'file' = a file uploaded while composing (fileHash = the core's tempName, read from its files provider), else null.
     */
    public static function keySource(array $values): ?string
    {
        if ('' !== (string) ($values['folder'] ?? '') && 0 < (int) ($values['uid'] ?? 0)) { return 'imap'; }
        $hash = $values['fileHash'] ?? null;
        return \is_string($hash) && '' !== $hash ? 'file' : null;
    }

    /**
     * Content-Type to serve an uploaded file inline, or null (download only). Never a type the browser would run as a
     * page from the webmail's origin: SVG and (X)HTML are refused, every other text/* becomes text/plain.
     */
    public static function inlineType(?string $mime): ?string
    {
        $type = \strtolower(\trim(\explode(';', (string) $mime, 2)[0]));
        if (\in_array($type, ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/avif', 'image/bmp', 'application/pdf'], true)
            || \preg_match('#^(audio|video)/[a-z0-9.+-]+$#', $type)) {
            return $type;
        }
        return \str_starts_with($type, 'text/') ? 'text/plain' : null;
    }
}
