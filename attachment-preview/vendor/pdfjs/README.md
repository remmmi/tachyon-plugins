# pdf.js (vendored)

pdfjs-dist 6.4.299, legacy build (`legacy/build/pdf.min.mjs`, `legacy/build/pdf.worker.min.mjs`), Apache-2.0 (`LICENSE`),
from `npm pack pdfjs-dist@6.4.299`. Used only to draw the first page of PDF attachments as thumbnails; served by the
plugin at `?/AttachmentPreview/pdfjs/<version>/<file>` (same origin, as the core's CSP requires).

sha256:
- `pdf.min.mjs` bccc24ea711db8e44503629519904a5292d73b9daaa214bbe7cdcc282b0f4259
- `pdf.worker.min.mjs` 145d2dd3ab0c86151011dba95acfa2d5336e2accd59388ea43dbee0efddaaec6

Upgrade: replace both files and `LICENSE`, update the version here and `PDFJS` in `attachment-preview.js`.
