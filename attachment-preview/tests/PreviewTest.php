<?php
declare(strict_types=1);
require __DIR__ . '/../lib/Preview.php';
use AttachmentPreview\Preview;
$ko = 0; $n = 0;
function ok(bool $c, string $m): void { global $ko, $n; $n++; if (!$c) { $ko++; echo "KO  $m\n"; } }
$conv = Preview::defaultExtensions();
ok(in_array('docx', $conv, true) && in_array('xlsx', $conv, true) && in_array('pptx', $conv, true) && in_array('odt', $conv, true) && in_array('rtf', $conv, true) && in_array('csv', $conv, true), 'default extensions');
ok(['docx', 'xls'] === Preview::convertibleExtensions("DOCX, xls\n"), 'setting: lowercased, space/comma/newline separators');
ok($conv === Preview::convertibleExtensions(null) && $conv === Preview::convertibleExtensions('  '), 'empty setting → defaults');
$r = fn(string $type, string $ext, bool $g = true) => Preview::rendererFor($type, $ext, $conv, $g);
ok('image' === $r('image', 'png'), 'png → image');
ok('pdf' === $r('pdf', 'pdf'), 'pdf → pdf');
ok('media' === $r('audio', 'mp3') && 'media' === $r('video', 'mp4'), 'mp3/mp4 → media');
ok('text' === $r('text', 'txt') && 'text' === $r('code', 'json') && 'text' === $r('eml', 'eml'), 'txt/json/eml → text');
ok('conversion' === $r('word', 'docx') && 'conversion' === $r('spreadsheet', 'xlsx') && 'conversion' === $r('presentation', 'pptx'), 'office → conversion');
ok('conversion' === $r('unknown', 'odt') && 'conversion' === $r('unknown', 'rtf'), 'convertible extension without core type → conversion');
ok('none' === $r('word', 'docx', false), 'Gotenberg disabled → none');
ok('none' === $r('unknown', 'exe') && 'none' === $r('unknown', ''), 'exe / no extension → none');
ok('none' === $r('unknown', 'exe') && 'none' === Preview::rendererFor('unknown', 'exe', $conv, true), 'invoice.pdf.exe: only the final extension counts');
ok('none' === Preview::rendererFor('unknown', 'odt', $conv, false), 'convertible extension, Gotenberg disabled → none');
ok('pdf' === Preview::rendererFor('unknown', 'pdf', $conv, true), 'pdf extension without core type → pdf');
ok('none' === $r('word', 'exe') && 'none' === $r('presentation', 'exe'), 'disguised: Office fileType + exe → none');
ok('none' === $r('pdf', 'exe'), 'disguised: pdf fileType + exe → none');
ok('none' === $r('pdf', ''), 'pdf fileType without extension → none');
ok('none' === $r('word', ''), 'word fileType without extension → none');
ok('conversion' === $r('spreadsheet', 'xlsx', true), 'xlsx, Gotenberg on → conversion');
ok(503 === Preview::convertFailureStatus(CURLE_COULDNT_RESOLVE_HOST, 0.0) && 503 === Preview::convertFailureStatus(CURLE_COULDNT_CONNECT, 0.0), 'cURL resolve/connect failure → 503');
ok(503 === Preview::convertFailureStatus(CURLE_OPERATION_TIMEDOUT, 0.0), 'connect timeout (never connected) → 503');
ok(502 === Preview::convertFailureStatus(CURLE_OPERATION_TIMEDOUT, 0.01), 'timeout after connect (slow conversion) → 502');
ok(502 === Preview::convertFailureStatus(0, 0.01), 'HTTP error / bad PDF → 502');
ok(40 === strlen(Preview::cacheKey('abc')) && Preview::cacheKey('abc') === Preview::cacheKey('abc') && Preview::cacheKey('abc') !== Preview::cacheKey('abd'), 'cacheKey = stable sha1');
ok('pdf.min.mjs' === Preview::pdfJsFile('pdf.min.mjs') && 'pdf.worker.min.mjs' === Preview::pdfJsFile('pdf.worker.min.mjs'), 'pdf.js: the two vendored files are served');
ok(null === Preview::pdfJsFile('../index.php') && null === Preview::pdfJsFile('pdf.sandbox.min.mjs') && null === Preview::pdfJsFile('') && null === Preview::pdfJsFile('LICENSE'), 'pdf.js: anything else (traversal, other files) → null');
// a key names either a message part (folder + uid) or a file uploaded while composing (fileHash = the core's tempName)
ok('imap' === Preview::keySource(['folder' => 'INBOX', 'uid' => 12, 'mimeIndex' => '2']), 'folder + uid → imap');
ok('file' === Preview::keySource(['fileHash' => 'a1b2c3', 'fileName' => 'devis.docx']), 'fileHash → file');
ok(null === Preview::keySource(['folder' => 'INBOX', 'uid' => 0]) && null === Preview::keySource(['folder' => '', 'uid' => 3]), 'no folder or uid < 1 → null');
ok(null === Preview::keySource(['fileHash' => '']) && null === Preview::keySource(['fileHash' => ['x']]) && null === Preview::keySource([]), 'empty or non-string fileHash, empty key → null');
ok('imap' === Preview::keySource(['folder' => 'INBOX', 'uid' => 5, 'fileHash' => 'x']), 'both → imap (the message part wins)');
// type served inline for an uploaded file: never anything a browser would run as a page
ok('application/pdf' === Preview::inlineType('application/pdf') && 'image/png' === Preview::inlineType('IMAGE/PNG; name=x'), 'pdf, png (case, parameters)');
ok('image/jpeg' === Preview::inlineType('image/jpeg') && 'audio/mpeg' === Preview::inlineType('audio/mpeg') && 'video/mp4' === Preview::inlineType('video/mp4'), 'jpeg, audio, video');
ok('text/plain' === Preview::inlineType('text/plain') && 'text/plain' === Preview::inlineType('text/csv') && 'text/plain' === Preview::inlineType('text/html'), 'text/* → text/plain (html never as a page)');
ok(null === Preview::inlineType('image/svg+xml') && null === Preview::inlineType('application/xhtml+xml') && null === Preview::inlineType('application/zip') && null === Preview::inlineType('') && null === Preview::inlineType(null), 'svg, xhtml, zip, empty → null');
echo ($ko ? "FAILED $ko/$n" : "OK $n tests"), "\n"; exit($ko ? 1 : 0);
