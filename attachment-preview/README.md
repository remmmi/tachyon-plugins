# attachment-preview

Tachyon (SnappyMail fork) plugin: a click on an attachment opens a **full-screen preview** over the webmail, Gmail style —
dark backdrop, file name and size top left, Download / Open in new tab / Close top right, ‹ › arrows to move between the
attachments of the same message. `Esc`, the close button or a click on the backdrop close it; the message stays open.
Images, PDF, audio, video and text are shown natively by the browser. Office, OpenDocument, RTF, CSV and similar files are
converted to PDF by an **optional** [Gotenberg](https://gotenberg.dev) service. No core template is overridden.
French: [README.fr.md](README.fr.md).

![A message with five attachments: thumbnails for the image and the PDF](docs/message-thumbnails.png)

| Word file, converted by Gotenberg | PDF | Image |
|---|---|---|
| ![Word document open in the viewer](docs/preview-docx.png) | ![PDF open in the viewer](docs/preview-pdf.png) | ![Image open in the viewer](docs/preview-image.png) |

More: [Excel file, converted](docs/preview-xlsx.png). The screenshots show a custom theme; the viewer itself looks the same
with any theme. All names and documents in them are made up.

- **Hooks**: `filter.app-data` (signed-in user only) → `Plugins['attachment-preview'] = {gotenbergEnabled,
  convertibleExtensions, maxSizeMb, prefetch}`, read client side with `rl.pluginSettingsGet('attachment-preview', …)`;
  `main.content-security-policy` (see Security); `addPartHook('AttachmentPreview', …)` → endpoint
  `?/AttachmentPreview/<RawKey>/`, where `<RawKey>` is the key the core already uses for its Download/View links
  (`AttachmentModel.download`), or a `fileHash` key for a file uploaded while composing (see Compose window).
- **Endpoint answers**: `200 application/pdf` (converted once, then served from the cache); `404` conversion disabled;
  `403` no session or key not belonging to the signed-in account; `413` attachment above `max_size_mb`; `503`
  Gotenberg unreachable (name not resolved, connection refused or connect timeout); `502` attachment unreadable over
  IMAP, HTTP error from Gotenberg, invalid PDF or conversion slower than `timeout`. The client only shows a fixed text per
  status (`404`/`503` "Conversion unavailable", `413` "File too large for preview", other "Conversion failed"); the detail (cURL/IMAP message) goes to the Tachyon log (`PLUGIN[WARNING]: attachment-preview: …`).
- **Files**: `index.php` (`AttachmentPreviewPlugin`), `lib/Preview.php` (pure helpers: default extensions, setting
  parsing, renderer choice, cache key), `attachment-preview.js` (overlay, renderers, keyboard, prefetch),
  `attachment-preview.css`, `langs/{en,fr}.json` (`UseLangs(true)`, keys `ATTACHMENT_PREVIEW/*`), `LICENSE`,
  `tests/PreviewTest.php`.
- **Click capture**: a plain click on `.attachmentsPlace .attachmentItem` opens the preview. The selection checkbox, the
  calendar button, selection mode, modified clicks (Ctrl/⌘/Shift/Alt) and PGP keys keep the core behaviour.
  The second click of a double-click (it lands on the freshly shown backdrop) does not close the viewer.
- **Keyboard**: `Esc` closes, `←` / `→` previous / next, `Tab` stays inside the dialog (`role=dialog`, `aria-modal`);
  the core's shortcuts are stopped while the viewer is open. On close the focus returns to the chip that opened it.
  Leaving the message (hash change) closes the viewer.
- **Prefetch** (setting `prefetch`, on by default): when a message is displayed, its convertible attachments are converted
  in the background (3 requests at a time, each once per page, paused while the tab is hidden, only below `max_size_mb`)
  and the PDF lands in the browser cache; up to 5 image previews are hinted with `<link rel="prefetch">`. The viewer then
  opens instantly. Errors are silent (`console.debug`).
- **Thumbnails** (same switch as `prefetch`): the first page of each PDF attachment (≤ 10 MB, `THUMB_MAX_MB`) is drawn
  by pdf.js into the attachment's icon box (`.attachmentIcon.ap-has-thumb > img.ap-thumb`, a `data:` JPEG: the core's
  CSP refuses `blob:` images), two at a time, once per attachment per page load. pdf.js 6.4.299 (legacy build,
  Apache-2.0) is vendored in `vendor/pdfjs/` and served by the plugin at `?/AttachmentPreview/pdfjs/<version>/<file>`
  (signed-in users, whitelist of two files, `Cache-Control: immutable`), same origin as the CSP requires. Images keep
  the core's own thumbnail (`show_attachment_thumbnail`). A failure leaves the type icon in place (console debug).
- **Compose window** (0.9): a file uploaded in the core's "New message" (`#V-PopupsCompose .attachmentList`) gets the
  same viewer as soon as its upload is complete (`complete()` and `tempName()` of the core's `ComposeAttachmentModel`):
  a plain click on its chip opens it, `←` / `→` go through the uploaded files, `Esc` closes the viewer only (capture phase:
  the compose window stays open), the chip's `×` still removes the file; a file still uploading or in error opens nothing.
  On upload completion its conversion starts (prefetch) and PDFs and images get a thumbnail in the chip. The key is the
  core's own RawKey format for these files (`{fileHash: tempName, fileName, mimeType, accountHash}`, base64url JSON).
  The core serves them as attachments only (`Raw/Download`, a PDF in an `<iframe>` becomes a download), so the plugin
  serves them at `?/AttachmentPreview/file/<RawKey>/` (`…/download` for the Download button): inline only for
  `Preview::inlineType()` (raster images, PDF, audio/video; any `text/*` as `text/plain`; SVG and HTML refused, `403`),
  type taken from the file name, `X-Content-Type-Options: nosniff`, `403` for another account's key or a message key,
  `404` for a file gone. The conversion endpoint reads such a key from the core's files provider instead of IMAP.
- **Cache JS**: the bundle is cached by `NAME@VERSION` → bump `VERSION` in `index.php` on every change to the js or css.

## Renderers

The first renderer whose `accepts(a)` is true wins (`a` = the core's `AttachmentModel`).

| Renderer | Accepts | Shows |
|---|---|---|
| `image` | `fileType` `image` | `<img class="ap-image">` from `a.linkPreview()` |
| `pdf` | extension `.pdf` | `<iframe class="ap-frame">` from `a.linkPreview()` (browser PDF viewer) |
| `media` | `fileType` `audio` / `video` | `<audio>` / `<video controls>` from `a.linkDownload()` |
| `text` | `fileType` `text`, `code`, `eml` | `<iframe class="ap-frame ap-frame-text">`, core `ViewAsPlain` |
| `conversion` | Gotenberg enabled and extension in `convert_extensions` | fetch `?/AttachmentPreview/<RawKey>/`, then `<iframe>` of the PDF; error panel by HTTP status |
| `none` | everything else | panel "No preview for this file type" + Download |

For `pdf` and `conversion` only the final extension counts: the core's `fileType` comes from the sender's
`Content-Type`, so `invoice.pdf.exe` sent as `application/pdf`, or an `.exe` sent with a Word type, gets `none`.
The same rule is applied server side by `Preview::rendererFor()`.

### Adding a renderer

```js
// in your own plugin's js, loaded after attachment-preview
window.attachmentPreview.renderers.unshift({
	name: 'markdown',
	accepts: a => 'md' === String(a.fileNameExt).toLowerCase(),
	link: a => a.linkDownload(),           // URL for "Open in new tab"; return false to hide the button
	render: async (a, container, status) => {
		status('Loading…');                // changes the wait label
		const text = await (await fetch(a.linkDownload(), { credentials: 'same-origin' })).text();
		const pre = document.createElement('pre');
		pre.textContent = text;
		container.appendChild(pre);        // the container is hidden until the promise resolves
	}
});
```

A rejected promise shows the "No preview" panel (or a conversion message for `conversion`). Public API:
`window.attachmentPreview = { open(list, index, opener), close(), renderers, rendererFor(a) }`.

## Gotenberg option

Admin → Extensions → attachment-preview:

| Setting | Default | Meaning |
|---|---|---|
| `gotenberg_enabled` | off | Off: Office files get the `none` renderer (download only) |
| `gotenberg_url` | `http://gotenberg:3000` | Must be reachable from the webmail server only |
| `max_size_mb` | 25 | Larger attachments get "File too large for preview" (413), not sent to Gotenberg |
| `timeout` | 60 | Total conversion timeout in seconds (minimum 5); the connect timeout is fixed at 3 s |
| `convert_extensions` | doc docx … md (see `Preview::defaultExtensions()`) | Space separated; empty = default list |
| `prefetch` | on | Background conversion and image hints when a message is displayed |

Settings are stored in `<data>/_data_/_default_/configs/plugin-attachment-preview.json`.

Docker compose (recommended): a `gotenberg` service on an `internal: true` network shared with the webmail container,
no published port, `no-new-privileges`, memory and pids limits:

```yaml
  gotenberg:
    image: gotenberg/gotenberg:8
    command: ["gotenberg", "--api-timeout=90s", "--libreoffice-auto-start=true"]
    mem_limit: 1g
    pids_limit: 512
    security_opt: ["no-new-privileges:true"]
    networks: [internal]
networks:
  internal:
    internal: true
```

Without compose: `docker run --rm -p 127.0.0.1:3000:3000 gotenberg/gotenberg:8` and `gotenberg_url` =
`http://127.0.0.1:3000` (or the host address as seen from the webmail container). **Keep it local**: Gotenberg has no
authentication, and LibreOffice/Chromium should not reach the internet (tracking pixels, SSRF).

## Security

- **Key check**: the endpoint decodes the RawKey with the core's `decodeRawKey()` and refuses (403) unless its
  `accountHash` is the signed-in account's. The attachment is read over IMAP with the user's own session
  (`MessageMimeStream`); the plugin never reads a file path from the request.
- **No public port** for Gotenberg (see above). The file name sent to Gotenberg is sanitised; only its extension matters.
- **Cache dir**: `<data>/_data_/_default_/cache/attachment-preview/<sha1(RawKey)>.pdf`, mode 0700, written through a
  unique `*.part` file then renamed. It is purged with the rest of the core cache.
- **Framing**: the PDF, text and conversion renderers use same-origin `<iframe>`s. The core otherwise sends
  `X-Frame-Options: DENY` on every response, so the plugin's `main.content-security-policy` hook adds
  `frame-ancestors 'self'` **when the admin defined none**: framing by any other origin stays blocked. An admin-defined
  `frame-ancestors` in `security.content_security_policy` is left untouched (then it must allow `'self'`). In core debug
  mode the CSP is sent as Report-Only: no anti-framing header at all while debugging.

## Limits

- No pagination or page thumbnails inside previews: the browser's PDF viewer does the paging.
- Conversion time is bounded by the admin `timeout`; a slow document beyond it gets "Conversion failed".
- Prefetch downloads the full converted PDF of every convertible attachment of a displayed message (by design: instant
  open); disable `prefetch` on slow links.
- The cache has no size limit and no expiry; orphan `*.part` files may remain if PHP dies between write and rename.
- Once the user clicked inside a PDF or text frame, the keyboard belongs to the frame (Chrome's PDF viewer cannot be
  reached from the page): `Esc` and arrows work again after a click on the top bar.
- If the core's raw view fails, the `pdf` and `text` renderers show a blank frame, not the "No preview" panel (an iframe
  reports no error).
- Debug mode: see Security (CSP Report-Only).
- Tested conversions: a minimal generated `.docx` (end-to-end test) and a jpeg forced through Gotenberg; no real-world
  Office attachment was available in the development mailbox.

## Version bump checklist

After a core upgrade, check: `AttachmentModel.download`, `linkPreview()`, `linkDownload()`, `fileType`, `fileNameExt`; the chip markup `.attachmentsPlace .attachmentItem`, `.checkboxAttachment`, `.attachmentCalendar`,
`.selection-mode`; the `V-MailMessageView` view model and its `listAttachments`; `rl.pluginSettingsGet`, `rl.i18n`,
`window.ko`; server side `Manager::RunAdditionalPart` (`addPartHook`), `Actions::decodeRawKey`,
`MailClient::MessageMimeStream`, `Account::ImapConnectAndLogin`, `getAccountFromToken`, the
`main.content-security-policy` hook and `CSP::get/add`, `Property` / `PluginPropertyType`. Then run the unit tests (`tests/`).

## Install

Copy the `attachment-preview` directory of the [release zip](https://github.com/remmmi/tachyon-plugins/releases)
(plugin files only, no `tests/`) into Tachyon's plugin directory (`data/_data_/_default_/plugins/` for a standard
install), then enable **Attachment Preview** in *Admin → Extensions*. From a clone of
[the repository](https://github.com/remmmi/tachyon-plugins), copy the `attachment-preview/` folder; clone outside
Tachyon's data folder, which Tachyon replaces when the plugin is reinstalled from the admin panel. Office conversion
stays off until you set up Gotenberg (see [Gotenberg option](#gotenberg-option)).

## Bug reports

Bug reports and questions: https://github.com/remmmi/tachyon-plugins/issues

## License

AGPL-3.0, like the core: see [LICENSE](LICENSE).
