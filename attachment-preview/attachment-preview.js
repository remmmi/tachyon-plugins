/* attachment-preview — full-screen preview of attachments.
   Renderers are modular: window.attachmentPreview.renderers is an ordered array of
   { name, accepts(a), render(a, container, status) → Promise, link?(a) → URL for "Open in new tab" (false hides it) };
   the container is already in the document but hidden until the promise resolves; status(text) changes the wait label;
   the first renderer whose accepts() is true wins, so unshift your own to add or override a format.
   Prefetch: when a message is displayed, convertible attachments are converted in the background
   (server-side cache) and image previews are hinted with <link rel="prefetch">; admin setting "prefetch".
   Compose window: a file uploaded into the core's "New message" (#V-PopupsCompose) gets the same viewer, thumbnail and
   prefetch as soon as its upload is complete, through composeItem() below (served by ?/AttachmentPreview/file/…). */
(() => {
	const rl = window.rl, ko = window.ko, PLUGIN = 'attachment-preview',
		setting = k => rl.pluginSettingsGet(PLUGIN, k),
		i18n = k => rl.i18n('ATTACHMENT_PREVIEW/' + k),
		// convertible extensions, or null when the Gotenberg conversion is disabled
		convertible = () => setting('gotenbergEnabled') ? setting('convertibleExtensions') || [] : null,
		ext = a => String(a.fileNameExt || (/\.([^.]+)$/.exec(a.fileName || '') || [])[1] || '').toLowerCase(),
		// same base as the core's serverRequestRaw (BASE = location.pathname without trailing slashes + '/')
		convertUrl = a => location.pathname.replace(/\/+$/, '') + '/?/AttachmentPreview/' + encodeURIComponent(a.download) + '/',
		// text, code and eml as plain text: the core's linkPreviewMain() covers text/eml only, code gets ''
		plainUrl = a => a.url || a.linkPreview().replace('/0/View/', '/0/ViewAsPlain/'),
		el = (tag, cls, text) => { const e = document.createElement(tag); cls && (e.className = cls); text && (e.textContent = text); return e; },
		icon = (name, title, onClick) => { const b = el('button', 'ap-btn ap-icon-' + name); b.type = 'button'; b.title = title; b.setAttribute('aria-label', title); b.addEventListener('click', onClick); return b; },
		ready = (node, onload) => new Promise((res, rej) => { node.addEventListener(onload, () => res(node), { once: true }); node.addEventListener('error', () => rej(new Error('load')), { once: true }); }),
		// an iframe fires no error event, and none at all when the browser hands the file to a download: reveal it anyway
		FRAME_REVEAL_MS = 4000,
		frameReady = f => Promise.race([ready(f, 'load'), new Promise(res => setTimeout(() => res(f), FRAME_REVEAL_MS))]);

	// a file uploaded in the compose window (core ComposeAttachmentModel: observables, tempName once uploaded) seen as
	// the AttachmentModel shape the renderers read; the key is the core's RawKey with fileHash (its Raw/Download format)
	const BASE = location.pathname.replace(/\/+$/, '') + '/',
		b64url = o => btoa(String.fromCharCode(...new TextEncoder().encode(JSON.stringify(o)))).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, ''),
		uploaded = m => !!(m && ko.isObservable(m.tempName) && m.complete?.() && m.tempName() && !m.error?.()),
		composeItem = m => {
			const fileName = m.fileName(), x = ext({ fileName }),
				// the upload's type, else the extension's (an upload may come back without one)
				mimeType = String(m.type() || { png: 'image/png', jpg: 'image/jpeg', jpeg: 'image/jpeg', gif: 'image/gif', webp: 'image/webp', txt: 'text/plain' }[x] || '').toLowerCase(),
				download = b64url({ fileHash: m.tempName(), fileName, mimeType, accountHash: rl.settings.get('accountHash') }),
				fileUrl = BASE + '?/AttachmentPreview/file/' + encodeURIComponent(download) + '/',
				a = { fileName, mimeType, download, estimatedSize: m.size() | 0, compose: true,
					friendlySize: () => m.friendlySize?.() || '', linkPreview: () => fileUrl, linkDownload: () => fileUrl + 'download' };
			a.fileType = /^image\/(jpeg|png|gif|webp|avif|bmp)$/.test(mimeType) ? 'image'
				: /^(audio|video)\//.test(mimeType) ? mimeType.split('/')[0]
				: 'text/plain' === mimeType ? 'text' : 'unknown';
			return a;
		},
		composeItems = vm => (vm.attachments?.() || []).filter(uploaded).map(composeItem);

	const renderers = [
		{ name: 'image', accepts: a => 'image' === a.fileType,
		  render: (a, c) => { const img = el('img', 'ap-image'); img.alt = a.fileName; img.src = a.linkPreview(); c.appendChild(img); return ready(img, 'load'); } },
		{ name: 'pdf', accepts: a => 'pdf' === ext(a),
		  render: (a, c) => { const f = el('iframe', 'ap-frame'); f.title = a.fileName; f.src = a.linkPreview(); c.appendChild(f); return frameReady(f); } },
		{ name: 'media', accepts: a => 'audio' === a.fileType || 'video' === a.fileType,
		  render: (a, c) => { const m = el('audio' === a.fileType ? 'audio' : 'video', 'ap-media'); m.controls = true; m.src = a.linkDownload(); c.appendChild(m); return ready(m, 'loadedmetadata'); } },
		{ name: 'text', accepts: a => ['text', 'code', 'eml'].includes(a.fileType), link: plainUrl,
		  render: (a, c) => { const f = el('iframe', 'ap-frame ap-frame-text'); f.title = a.fileName; f.src = plainUrl(a); c.appendChild(f); return frameReady(f); } },
		{ name: 'conversion', link: convertUrl,
		  accepts: a => { const list = convertible(); return !!list && list.includes(ext(a)); },
		  render: async (a, c, status) => {
			const src = convertUrl(a);
			status(i18n('CONVERTING'));
			const r = await fetch(src, { credentials: 'same-origin' });
			// branch on the HTTP status only, never on the body
			if (!r.ok) { throw new Error(413 === r.status ? 'TOO_LARGE' : [404, 503].includes(r.status) ? 'CONVERSION_UNAVAILABLE' : 'CONVERSION_FAILED'); }
			// the iframe gets the same URL: answered from the HTTP cache (private, max-age) or the server cache
			const f = el('iframe', 'ap-frame'); f.title = a.fileName; f.src = src; c.appendChild(f); return frameReady(f);
		  } },
		{ name: 'none', accepts: () => true, link: () => false,
		  render: (a, c) => { c.appendChild(panel(i18n('NO_PREVIEW'), a)); return Promise.resolve(); } }
	];
	const rendererOf = a => renderers.find(r => r.accepts(a)),
		rendererFor = a => rendererOf(a).name,
		panel = (text, a) => { const p = el('div', 'ap-panel'); p.appendChild(el('div', 'ap-panel-text', text)); const d = el('a', 'ap-panel-btn', i18n('DOWNLOAD')); d.href = a.linkDownload(); d.download = a.fileName; p.appendChild(d); return p; };

	let state = null; // { root, list, index, opener, token }
	const show = async () => {
		const a = state.list[state.index], root = state.root, body = root.querySelector('.ap-body'),
			r = rendererOf(a), c = el('div', 'ap-content ap-loading'), wait = el('div', 'ap-wait', i18n('LOADING')), token = state.token = {};
		root.querySelector('.ap-name').textContent = a.fileName;
		root.querySelector('.ap-size').textContent = a.friendlySize ? a.friendlySize() : '';
		root.querySelector('.ap-download').href = a.linkDownload();
		root.querySelector('.ap-download').download = a.fileName || '';
		const op = root.querySelector('.ap-open'), link = r.link ? r.link(a) : (a.linkPreview ? a.linkPreview() : a.linkDownload());
		op.hidden = !link; link && (op.href = link);
		root.querySelector('.ap-counter').textContent = state.list.length > 1 ? (state.index + 1) + ' / ' + state.list.length : '';
		// the content goes into the document right away (a detached iframe never loads), hidden behind the wait label
		body.textContent = ''; body.appendChild(wait); body.appendChild(c);
		try { await r.render(a, c, text => { wait.textContent = text; }); if (state && state.token === token) { wait.remove(); c.classList.remove('ap-loading'); } }
		catch (e) {
			if (state && state.token === token) {
				const key = ['TOO_LARGE', 'CONVERSION_UNAVAILABLE', 'CONVERSION_FAILED'].includes(e.message) ? e.message
					: ('conversion' === r.name ? 'CONVERSION_FAILED' : 'NO_PREVIEW');
				body.textContent = ''; body.appendChild(panel(i18n(key), a));
			}
		}
	};
	const close = () => {
		if (!state) return;
		state.root.remove(); // a detached <audio>/<video> is paused by the browser
		removeEventListener('keydown', onKey, true);
		const o = state.opener; state = null;
		// give the focus back where it came from; a non-focusable opener (the <li> chip) becomes focusable by script only
		if (o && o.focus && o.isConnected) {
			o.hasAttribute('tabindex') || o.matches('a[href], button') || o.setAttribute('tabindex', '-1');
			o.focus();
		}
	};
	const step = d => { if (!state || state.list.length < 2) return; state.index = (state.index + d + state.list.length) % state.list.length; show(); };
	// keep Tab inside the dialog (aria-modal)
	const trap = e => {
		const f = Array.from(state.root.querySelectorAll('button, a[href], iframe, audio, video, [tabindex]'))
			.filter(x => !x.hidden && 'hidden' !== getComputedStyle(x).visibility && x.offsetParent);
		if (!f.length) return;
		const first = f[0], last = f[f.length - 1], cur = document.activeElement;
		if (!state.root.contains(cur)) { e.preventDefault(); first.focus(); }
		else if (e.shiftKey && cur === first) { e.preventDefault(); last.focus(); }
		else if (!e.shiftKey && cur === last) { e.preventDefault(); first.focus(); }
	};
	// window, capture phase: runs before the core's shortcuts (document, bubble) and stops them while open
	const onKey = e => {
		if (!state) return;
		e.stopPropagation();
		if ('Escape' === e.key) { e.preventDefault(); close(); }
		else if ('ArrowRight' === e.key) { e.preventDefault(); step(1); }
		else if ('ArrowLeft' === e.key) { e.preventDefault(); step(-1); }
		else if ('Tab' === e.key) { trap(e); }
	};
	const open = (list, index, opener) => {
		close();
		const root = el('div', 'ap-root'); root.id = 'attachment-preview';
		root.setAttribute('role', 'dialog'); root.setAttribute('aria-modal', 'true'); root.setAttribute('aria-labelledby', 'ap-name');
		const bar = el('div', 'ap-bar'), info = el('div', 'ap-info'), actions = el('div', 'ap-actions'), name = el('div', 'ap-name');
		name.id = 'ap-name';
		info.appendChild(name); info.appendChild(el('div', 'ap-size')); info.appendChild(el('div', 'ap-counter'));
		const dl = el('a', 'ap-btn ap-icon-download ap-download'); dl.title = i18n('DOWNLOAD'); dl.setAttribute('aria-label', i18n('DOWNLOAD'));
		const op = el('a', 'ap-btn ap-icon-open ap-open'); op.title = i18n('OPEN'); op.target = '_blank'; op.rel = 'noopener'; op.setAttribute('aria-label', i18n('OPEN'));
		actions.appendChild(dl); actions.appendChild(op); actions.appendChild(icon('close', i18n('CLOSE'), close));
		bar.appendChild(info); bar.appendChild(actions);
		const body = el('div', 'ap-body');
		root.appendChild(bar); root.appendChild(icon('prev', i18n('PREVIOUS'), () => step(-1))); root.appendChild(body); root.appendChild(icon('next', i18n('NEXT'), () => step(1)));
		list.length < 2 && root.classList.add('ap-single');
		// a click on the backdrop (outside the file itself and the controls) closes; the second click of a
		// double-click on the chip lands on the fresh backdrop (e.detail 2) and must not close what the first opened
		root.addEventListener('click', e => { if (e.detail < 2 && (e.target === root || e.target === body || e.target.classList.contains('ap-content'))) close(); });
		document.body.appendChild(root);
		addEventListener('keydown', onKey, true);
		state = { root, list, index: Math.max(0, Math.min(index | 0, list.length - 1)), opener };
		show();
		root.querySelector('.ap-icon-close').focus();
	};

	// capture: a plain click on an attachment chip opens the preview; checkbox, calendar button,
	// selection mode, modified clicks and PGP keys keep the core behaviour
	document.addEventListener('click', e => {
		const li = e.target.closest && e.target.closest('.attachmentsPlace .attachmentItem, #V-PopupsCompose .attachmentList .attachmentItem');
		if (li && li.closest('#V-PopupsCompose')) { openCompose(e, li); return; }
		if (!li || e.target.closest('.checkboxAttachment, .attachmentCalendar') || li.closest('.selection-mode')
			|| e.ctrlKey || e.metaKey || e.shiftKey || e.altKey || 0 !== e.button) return;
		const items = Array.from(li.parentElement.children).filter(x => x.classList.contains('attachmentItem')),
			models = items.map(x => ko.dataFor(x)), index = items.indexOf(li), model = models[index];
		if (!model || !model.linkDownload || 'application/pgp-keys' === model.mimeType) return;
		const kept = models.filter(Boolean);
		e.preventDefault(); e.stopPropagation();
		open(kept, kept.indexOf(model), e.target.closest('a[href]') || li);
	}, true);

	// compose chip: the × (cancel) and a file still uploading or in error keep the core behaviour
	const openCompose = (e, li) => {
		if (e.target.closest('.close') || e.ctrlKey || e.metaKey || e.shiftKey || e.altKey || 0 !== e.button) return;
		const model = ko.dataFor(li);
		if (!uploaded(model)) return;
		const ready = Array.from(li.parentElement.children).map(x => ko.dataFor(x)).filter(uploaded);
		e.preventDefault(); e.stopPropagation();
		open(ready.map(composeItem), ready.indexOf(model), li);
	};

	// prefetch on message display: never visible to the user, never blocks the viewer
	const MAX_PARALLEL = 3, MAX_IMAGES = 5, requested = new Set(), queue = [];
	let running = 0;
	const pump = () => {
		while (running < MAX_PARALLEL && queue.length && !document.hidden) {
			const src = queue.shift();
			running++;
			fetch(src, { credentials: 'same-origin', priority: 'low' })
				.then(r => r.ok ? r.arrayBuffer() : null) // read the body so the PDF lands in the HTTP cache
				.catch(err => console.debug('attachment-preview: prefetch skipped', err && err.message))
				.finally(() => { running--; pump(); });
		}
	};
	document.addEventListener('visibilitychange', pump);
	const prefetch = list => {
		if (false === setting('prefetch') || !Array.isArray(list) || !list.length) return;
		const max = Math.max(1, setting('maxSizeMb') | 0 || 25) * 1048576;
		let images = 0;
		list.forEach(a => {
			try {
				if (!a || a.url || !a.download) return;
				const name = rendererFor(a);
				if ('conversion' === name && (a.estimatedSize || 0) <= max) {
					const src = convertUrl(a);
					requested.has(src) || (requested.add(src), queue.push(src));
				} else if ('image' === name && images < MAX_IMAGES) {
					images++;
					const href = a.linkPreview();
					if (!requested.has(href)) {
						requested.add(href);
						const l = document.createElement('link'); l.rel = 'prefetch'; l.href = href; l.onload = l.onerror = () => l.remove(); document.head.appendChild(l);
					}
				}
			} catch (err) { console.debug('attachment-preview: prefetch skipped', err && err.message); }
		});
		pump();
	};
	addEventListener('rl-view-model', e => {
		const vm = e.detail;
		if ('V-MailMessageView' !== vm?.viewModelDom?.id || !ko.isObservable(vm.listAttachments)) return;
		vm.listAttachments.subscribe(prefetch);
		prefetch(vm.listAttachments());
	});
	// compose: as soon as an upload completes (tempName set), its conversion and its thumbnail start
	addEventListener('rl-view-model', e => {
		const vm = e.detail;
		if ('V-PopupsCompose' !== vm?.viewModelDom?.id || !ko.isObservable(vm.attachments)) return;
		ko.computed(() => composeItems(vm).map(a => a.download).join(' ')).subscribe(() => {
			const list = composeItems(vm);
			prefetch(list);
			requestAnimationFrame(decorate);
		});
	});

	// thumbnails: the first page of PDF attachments, drawn by pdf.js (vendor/pdfjs, served by the plugin on the same
	// origin) into the attachment's icon box (.attachmentIcon.ap-has-thumb > img.ap-thumb). Images keep the core's own
	// thumbnail (ViewThumbnail). Same switch as the prefetch (background work on message display); PDFs above
	// THUMB_MAX_MB are skipped (the whole file is downloaded to draw page 1). Failures leave the icon as it was.
	const PDFJS = '6.4.299', THUMB_MAX_MB = 10, THUMB_WIDTH = 360, THUMB_PARALLEL = 2,
		pdfjsUrl = f => location.pathname.replace(/\/+$/, '') + '/?/AttachmentPreview/pdfjs/' + PDFJS + '/' + f,
		thumbs = new Map(), thumbQueue = [];   // a.download → Promise<data URL | null>
	let pdfjs = null, thumbRunning = 0;
	const loadPdfJs = () => pdfjs || (pdfjs = import(pdfjsUrl('pdf.min.mjs')).then(lib => {
			lib.GlobalWorkerOptions.workerSrc = pdfjsUrl('pdf.worker.min.mjs');
			return lib;
		})),
		drawThumb = async a => {
			const lib = await loadPdfJs(), task = lib.getDocument({ url: a.linkDownload(), isEvalSupported: false });
			try {
				const doc = await task.promise;
				const page = await doc.getPage(1), base = page.getViewport({ scale: 1 }),
					viewport = page.getViewport({ scale: THUMB_WIDTH / base.width }), canvas = document.createElement('canvas');
				canvas.width = Math.ceil(viewport.width);
				canvas.height = Math.ceil(viewport.height);
				await page.render({ canvas, canvasContext: canvas.getContext('2d'), viewport }).promise;
				return canvas.toDataURL('image/jpeg', .85);   // data: — the core's CSP (img-src 'self' data:) refuses blob:
			} finally { task.destroy(); }   // pdf.js 6: destroy() lives on the loading task
		},
		pumpThumbs = () => {
			while (thumbRunning < THUMB_PARALLEL && thumbQueue.length) {
				const job = thumbQueue.shift();
				thumbRunning++;
				drawThumb(job.a).then(job.done, err => { console.debug('attachment-preview: thumbnail skipped', err && err.message); job.done(null); })
					.finally(() => { thumbRunning--; pumpThumbs(); });
			}
		},
		thumbFor = a => {
			if (!thumbs.has(a.download)) {
				thumbs.set(a.download, new Promise(done => { thumbQueue.push({ a, done }); pumpThumbs(); }));
			}
			return thumbs.get(a.download);
		},
		decorate = () => {
			if (false === setting('prefetch')) return;
			document.querySelectorAll('#V-MailMessageView .attachmentsPlace .attachmentItem:not([data-ap-thumb]), #V-PopupsCompose .attachmentList .attachmentItem:not([data-ap-thumb])').forEach(li => {
				let a = ko.dataFor(li);
				if (a && ko.isObservable(a.tempName)) {
					if (!uploaded(a)) return;   // still uploading: decorated when the upload completes
					a = composeItem(a);
				}
				// compose: an image is its own thumbnail (the core draws none there); PDFs as in a message
				const image = a?.compose && 'image' === a.fileType;
				if (!a || a.url || !a.download || (!image && 'pdf' !== ext(a)) || (a.estimatedSize || 0) > THUMB_MAX_MB * 1048576) {
					li.dataset.apThumb = 'none';
					return;
				}
				li.dataset.apThumb = 'pending';
				(image ? Promise.resolve(a.linkPreview()) : thumbFor(a)).then(url => {
					const box = url && li.querySelector('.attachmentIcon');
					li.dataset.apThumb = box ? 'done' : 'none';
					if (!box || box.querySelector('.ap-thumb')) return;
					const img = el('img', 'ap-thumb');
					img.alt = '';
					img.src = url;
					box.prepend(img);
					box.classList.add('ap-has-thumb');
				});
			});
		};
	let decorating = false;
	new MutationObserver(() => {
		if (!decorating) { decorating = true; requestAnimationFrame(() => { decorating = false; decorate(); }); }
	}).observe(document.body, { childList: true, subtree: true });   // #rl-right (message) and #rl-popups (compose)

	// leaving the message (folder change, back button) closes the viewer; close() is a no-op when nothing is open
	addEventListener('hashchange', close);

	window.attachmentPreview = { open, close, renderers, rendererFor };
})();
