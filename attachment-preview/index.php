<?php
/**
 * attachment-preview — full-screen preview of attachments (images, PDF, audio/video, text natively; Office and
 * other documents converted to PDF by an optional Gotenberg service). No core template is overridden.
 * Endpoints: ?/AttachmentPreview/<RawKey>/ (conversion; RawKey = the key the core already uses for Download/View links,
 * or a fileHash key for a file uploaded while composing) and ?/AttachmentPreview/file/<RawKey>/ (that uploaded file).
 * License: AGPL-3.0 (see LICENSE).
 */
require_once __DIR__ . '/lib/Preview.php';

class AttachmentPreviewPlugin extends \Tachyon\Plugins\AbstractPlugin
{
    const NAME = 'Attachment Preview';
    const AUTHOR = 'remmmi';
    const URL = 'https://github.com/remmmi/tachyon-plugins';
    const VERSION = '1.0';
    const RELEASE = '2026-12-09';
    const LICENSE = 'AGPL-3.0-or-later';
    const REQUIRED = '2.36.0';
    const CATEGORY = 'Messages';
    const DESCRIPTION = 'Full-screen preview of attachments (images, PDF, audio, video, text) with optional conversion of Office documents to PDF through a Gotenberg service.';

    const CACHE_DIR = 'attachment-preview';
    const CONNECT_TIMEOUT = 3; // seconds: an unreachable Gotenberg must fail fast, whatever the conversion timeout

    public function Init(): void
    {
        $this->UseLangs(true);
        $this->addJs('attachment-preview.js');
        $this->addCss('attachment-preview.css');
        $this->addHook('filter.app-data', 'AppData');
        $this->addHook('main.content-security-policy', 'AllowSameOriginFrames');
        $this->addPartHook('AttachmentPreview', 'ServiceConvert');
    }

    protected function configMapping(): array
    {
        return [
            \Tachyon\Plugins\Property::NewInstance('gotenberg_enabled')->SetLabel('Enable Gotenberg conversion')
                ->SetType(\Tachyon\Enumerations\PluginPropertyType::BOOL)->SetDefaultValue(false)
                ->SetDescription('Convert Office/OpenDocument/RTF/CSV attachments to PDF with a Gotenberg service (https://gotenberg.dev). Off: those files get no preview, only a download button.'),
            \Tachyon\Plugins\Property::NewInstance('gotenberg_url')->SetLabel('Gotenberg URL')
                ->SetType(\Tachyon\Enumerations\PluginPropertyType::STRING)->SetDefaultValue('http://gotenberg:3000')
                ->SetDescription('Reachable from the webmail server only (never publish it to the internet).'),
            \Tachyon\Plugins\Property::NewInstance('max_size_mb')->SetLabel('Max attachment size to convert (MB)')
                ->SetType(\Tachyon\Enumerations\PluginPropertyType::INT)->SetDefaultValue(25),
            \Tachyon\Plugins\Property::NewInstance('timeout')->SetLabel('Conversion timeout (seconds)')
                ->SetType(\Tachyon\Enumerations\PluginPropertyType::INT)->SetDefaultValue(60),
            \Tachyon\Plugins\Property::NewInstance('convert_extensions')->SetLabel('Extensions sent to Gotenberg')
                ->SetType(\Tachyon\Enumerations\PluginPropertyType::STRING_TEXT)
                ->SetDefaultValue(\implode(' ', \AttachmentPreview\Preview::defaultExtensions()))
                ->SetDescription('Space separated, lowercase. Empty = built-in default list.'),
            \Tachyon\Plugins\Property::NewInstance('prefetch')->SetLabel('Prefetch previews')
                ->SetType(\Tachyon\Enumerations\PluginPropertyType::BOOL)->SetDefaultValue(true)
                ->SetDescription('When a message is displayed, convert its attachments in the background (max 3 at a time) and hint image previews to the browser, so the viewer opens instantly.'),
        ];
    }

    private function gotenbergEnabled(): bool { return (bool) $this->Config()->Get('plugin', 'gotenberg_enabled', false); }
    private function convertible(): array { return \AttachmentPreview\Preview::convertibleExtensions((string) $this->Config()->Get('plugin', 'convert_extensions', '')); }

    public function AppData(bool $bAdmin, array &$aAppData): void
    {
        if ($bAdmin || empty($aAppData['Auth'])) { return; }
        $aAppData['Plugins']['attachment-preview'] = [
            'gotenbergEnabled' => $this->gotenbergEnabled(),
            'convertibleExtensions' => $this->convertible(),
            'maxSizeMb' => (int) $this->Config()->Get('plugin', 'max_size_mb', 25),
            'prefetch' => (bool) $this->Config()->Get('plugin', 'prefetch', true),
        ];
    }

    /**
     * The viewer shows PDF, text and converted files in an <iframe> of the webmail's own endpoints. Without a
     * frame-ancestors directive the core sends X-Frame-Options: DENY on every response and the browser refuses
     * to display them. 'self' only allows the webmail itself: framing by any other origin stays blocked.
     * An admin-defined frame-ancestors (security.content_security_policy) is left untouched.
     */
    public function AllowSameOriginFrames(\Tachyon\Util\HTTP\CSP $oCSP): void
    {
        if (!$oCSP->get('frame-ancestors')) {
            $oCSP->add('frame-ancestors', "'self'");
        }
    }

    /** Fixed, generic text to the client; the detail (cURL/IMAP message, internal host) goes to the log only. */
    private function reply(int $code, string $text, string $detail = ''): bool
    {
        \MailSo\Base\Http::StatusHeader($code);
        \header('Content-Type: text/plain; charset=utf-8');
        echo $text;
        if (200 !== $code) {
            $this->Manager()->WriteLog('attachment-preview: ' . $code . ' ' . $text . ('' !== $detail ? ' (' . $detail . ')' : ''), \LOG_WARNING);
        }
        return true;
    }

    /** IMAP login for this request (the core's initMailClientConnection is protected). */
    private function imap(\Tachyon\Model\Account $oAccount): void
    {
        $oActions = $this->Manager()->Actions();
        if (!$oActions->ImapClient()->IsLoggined()) {
            $oAccount->ImapConnectAndLogin($this->Manager(), $oActions->ImapClient(), \Tachyon\Api::Config());
        }
    }

    /** The signed-in account and the decoded key when the key belongs to it, else null. */
    private function keyOf(string $sRawKey): ?array
    {
        try { $oAccount = $this->Manager()->Actions()->getAccountFromToken(); } catch (\Throwable $e) { return null; }
        if (!$oAccount) { return null; }
        $aValues = $this->Manager()->Actions()->decodeRawKey($sRawKey);
        if (empty($aValues['accountHash']) || $aValues['accountHash'] !== $oAccount->Hash()
            || null === \AttachmentPreview\Preview::keySource($aValues)) {
            return null;
        }
        return [$oAccount, $aValues];
    }

    /**
     * ?/AttachmentPreview/<RawKey>/ → PDF (converted once, then served from cache).
     * ?/AttachmentPreview/file/<RawKey>/[download] → a file uploaded while composing, inline when its type is safe.
     * ?/AttachmentPreview/pdfjs/<version>/<file> → vendored pdf.js.
     * RawKey: the core's key, either a message part (folder, uid, mimeIndex) or an uploaded file (fileHash = tempName).
     */
    public function ServiceConvert(string ...$aPaths): bool
    {
        if ('pdfjs' === ($aPaths[1] ?? '')) { return $this->servePdfJs((string) ($aPaths[3] ?? '')); }
        if ('file' === ($aPaths[1] ?? '')) { return $this->serveUploaded((string) ($aPaths[2] ?? ''), 'download' === ($aPaths[3] ?? '')); }
        if (!$this->gotenbergEnabled()) { return $this->reply(404, 'conversion disabled'); }
        $sRawKey = (string) ($aPaths[1] ?? '');
        $aKey = $this->keyOf($sRawKey);
        if (!$aKey) { return $this->reply(403, 'invalid key'); }
        [$oAccount, $aValues] = $aKey;
        $sDir = APP_PRIVATE_DATA . 'cache/' . self::CACHE_DIR . '/';
        \is_dir($sDir) || \mkdir($sDir, 0700, true);
        $sPdf = $sDir . \AttachmentPreview\Preview::cacheKey($sRawKey) . '.pdf';
        if (!\is_file($sPdf)) {
            $iMax = \max(1, (int) $this->Config()->Get('plugin', 'max_size_mb', 25)) * 1024 * 1024;
            // The extension tells LibreOffice the source format: keep it, sanitise the rest.
            $sName = \preg_replace('/[^\w.\-]+/u', '_', (string) ($aValues['fileName'] ?? 'attachment')) ?: 'attachment';
            $sName = \mb_substr($sName, -80);
            $sTmp = \rtrim(\sys_get_temp_dir(), '/') . '/ap-' . \bin2hex(\random_bytes(8)) . '-' . $sName;
            // Exceptions thrown inside this callback are swallowed by the core IMAP parser
            // (MailSo\Imap\Traits\ResponseParser::partialResponseLiteralCallbacks): report through flags instead.
            $bTooLarge = false;
            $bWritten = false;
            $fCopy = function ($rResource) use ($sTmp, $iMax, &$bTooLarge, &$bWritten) {
                $w = \fopen($sTmp, 'wb');
                if (!$w) { return; }
                $n = 0;
                while (\is_resource($rResource) && !\feof($rResource)) {
                    $chunk = \fread($rResource, 65536);
                    if (false === $chunk) { break; }
                    $n += \strlen($chunk);
                    if ($n > $iMax) { $bTooLarge = true; break; }
                    \fwrite($w, $chunk);
                }
                \fclose($w);
                $bWritten = !$bTooLarge;
            };
            try {
                if ('file' === \AttachmentPreview\Preview::keySource($aValues)) {
                    $rFile = $this->Manager()->Actions()->FilesProvider()->GetFile($oAccount, (string) $aValues['fileHash']);
                    $bOk = \is_resource($rFile);
                    if ($bOk) { $fCopy($rFile); \fclose($rFile); }
                } else {
                    $this->imap($oAccount);
                    $bOk = $this->Manager()->Actions()->MailClient()->MessageMimeStream($fCopy,
                        (string) $aValues['folder'], (int) $aValues['uid'], (string) ($aValues['mimeIndex'] ?? ''));
                }
            } catch (\Throwable $e) {
                \is_file($sTmp) && \unlink($sTmp);
                return $this->reply(502, 'attachment unavailable', $e->getMessage());
            }
            if ($bTooLarge) {
                \is_file($sTmp) && \unlink($sTmp);
                return $this->reply(413, 'file too large for preview');
            }
            if (!$bOk || !$bWritten || !\is_file($sTmp)) {
                \is_file($sTmp) && \unlink($sTmp);
                return $this->reply(502, 'attachment unavailable', 'empty fetch');
            }
            try {
                $aError = $this->convert($sTmp, $sPdf);
            } catch (\Throwable $e) {
                $aError = ['conversion failed', $e->getMessage()];
            }
            \is_file($sTmp) && \unlink($sTmp);
            if ($aError) { return $this->reply($aError[2] ?? 502, $aError[0], $aError[1]); }
        }
        \header('Content-Type: application/pdf');
        \header('Content-Disposition: inline; filename="preview.pdf"');
        \header('Cache-Control: private, max-age=86400');
        \header('Content-Length: ' . \filesize($sPdf));
        \readfile($sPdf);
        return true;
    }

    /**
     * A file uploaded while composing (the core's tempName, in its files provider), for the viewer: inline when
     * Preview::inlineType() allows its type (taken from the file name, the key's type as fallback), else 403; as an
     * attachment with $bDownload. The core's own Raw/Download serves these files as attachments only, which a PDF
     * <iframe> turns into a download. nosniff: the browser never second-guesses the type.
     */
    private function serveUploaded(string $sRawKey, bool $bDownload): bool
    {
        $aKey = $this->keyOf($sRawKey);
        if (!$aKey || 'file' !== \AttachmentPreview\Preview::keySource($aKey[1])) { return $this->reply(403, 'invalid key'); }
        [$oAccount, $aValues] = $aKey;
        $sName = (string) ($aValues['fileName'] ?? 'attachment');
        $sType = \Tachyon\Util\File\MimeType::fromFilename($sName) ?: (string) ($aValues['mimeType'] ?? '');
        $sInline = \AttachmentPreview\Preview::inlineType($sType);
        if (!$bDownload && null === $sInline) { return $this->reply(403, 'type not previewable'); }
        $oFiles = $this->Manager()->Actions()->FilesProvider();
        $rFile = $oFiles->GetFile($oAccount, (string) $aValues['fileHash']);
        if (!\is_resource($rFile)) { return $this->reply(404, 'file not found'); }
        \header('Content-Type: ' . ($bDownload ? 'application/octet-stream' : $sInline . ('text/plain' === $sInline ? '; charset=utf-8' : '')));
        \header('X-Content-Type-Options: nosniff');
        \MailSo\Base\Http::setContentDisposition($bDownload ? 'attachment' : 'inline', ['filename' => $sName]);
        \header('Cache-Control: private, max-age=3600');
        $iSize = $oFiles->FileSize($oAccount, (string) $aValues['fileHash']);
        0 < $iSize && \header('Content-Length: ' . $iSize);
        \fpassthru($rFile);
        \fclose($rFile);
        return true;
    }

    /**
     * ?/AttachmentPreview/pdfjs/<version>/<file> → vendored pdf.js (PDF thumbnails), for signed-in users only.
     * Same origin because the core's CSP only allows 'self' scripts and workers; the version in the path busts the cache.
     */
    private function servePdfJs(string $sName): bool
    {
        try { $oAccount = $this->Manager()->Actions()->getAccountFromToken(); } catch (\Throwable $e) { $oAccount = null; }
        if (!$oAccount) { return $this->reply(403, 'no account'); }
        $sFile = \AttachmentPreview\Preview::pdfJsFile($sName);
        if (null === $sFile) { return $this->reply(404, 'not found'); }
        $sPath = __DIR__ . '/vendor/pdfjs/' . $sFile;
        \header('Content-Type: text/javascript; charset=utf-8');
        \header('Cache-Control: private, max-age=31536000, immutable');
        \header('Content-Length: ' . \filesize($sPath));
        \readfile($sPath);
        return true;
    }

    /**
     * POST the file to Gotenberg's LibreOffice route and store the PDF in the cache.
     * Returns null on success, else [public text, log detail, HTTP status].
     */
    private function convert(string $sSource, string $sPdf): ?array
    {
        $sUrl = \rtrim((string) $this->Config()->Get('plugin', 'gotenberg_url', 'http://gotenberg:3000'), '/') . '/forms/libreoffice/convert';
        $ch = \curl_init($sUrl);
        \curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => ['files' => new \CURLFile($sSource, 'application/octet-stream', \basename($sSource))],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT,
            CURLOPT_TIMEOUT => \max(5, (int) $this->Config()->Get('plugin', 'timeout', 60)),
        ]);
        $body = \curl_exec($ch);
        $code = (int) \curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = \curl_error($ch);
        $errno = \curl_errno($ch);
        $connect = (float) \curl_getinfo($ch, CURLINFO_CONNECT_TIME);
        \curl_close($ch);
        if (false === $body || '' !== $err) {
            $status = \AttachmentPreview\Preview::convertFailureStatus($errno, $connect);
            return [503 === $status ? 'gotenberg unavailable' : 'conversion failed', $err, $status];
        }
        if (200 !== $code || '' === $body || '%PDF' !== \substr($body, 0, 4)) { return ['conversion failed', 'gotenberg http ' . $code, 502]; }
        // Unique temp name per request: two concurrent conversions of the same key never share a .part file.
        $sTmpPdf = $sPdf . '.' . \bin2hex(\random_bytes(6)) . '.part';
        $bOk = false !== \file_put_contents($sTmpPdf, $body) && \rename($sTmpPdf, $sPdf);
        \is_file($sTmpPdf) && \unlink($sTmpPdf);
        // A failed rename while the PDF exists means a concurrent request stored it first: same content, success.
        return ($bOk || \is_file($sPdf)) ? null : ['conversion failed', 'cache write failed', 502];
    }
}
