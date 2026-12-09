# attachment-preview

Plugin Tachyon (fork de SnappyMail) : un clic sur une pièce jointe ouvre un **aperçu plein écran** par-dessus le webmail,
comme Gmail — fond sombre, nom et taille du fichier en haut à gauche, Télécharger / Ouvrir dans un onglet / Fermer en haut
à droite, flèches ‹ › pour passer d'une pièce jointe à l'autre du même message. `Échap`, le bouton Fermer ou un clic sur le
fond ferment l'aperçu ; le message reste ouvert. Images, PDF, audio, vidéo et texte sont affichés nativement par le
navigateur. Les fichiers Office, OpenDocument, RTF, CSV et apparentés sont convertis en PDF par un service
[Gotenberg](https://gotenberg.dev) **optionnel**. Aucun gabarit du core n'est écrasé.
English: [README.md](README.md).

![Un message avec cinq pièces jointes : vignettes de l'image et du PDF](docs/message-thumbnails.png)

| Fichier Word, converti par Gotenberg | PDF | Image |
|---|---|---|
| ![Document Word ouvert dans l'aperçu](docs/preview-docx.png) | ![PDF ouvert dans l'aperçu](docs/preview-pdf.png) | ![Image ouverte dans l'aperçu](docs/preview-image.png) |

Aussi : [fichier Excel, converti](docs/preview-xlsx.png). Les captures montrent un thème personnalisé ; l'aperçu est le même
avec n'importe quel thème. Les noms et documents affichés sont fictifs.

- **Hooks** : `filter.app-data` (utilisateur connecté seulement) → `Plugins['attachment-preview'] = {gotenbergEnabled,
  convertibleExtensions, maxSizeMb, prefetch}`, lu côté client par `rl.pluginSettingsGet('attachment-preview', …)` ;
  `main.content-security-policy` (voir Sécurité) ; `addPartHook('AttachmentPreview', …)` → point d'entrée
  `?/AttachmentPreview/<RawKey>/`, où `<RawKey>` est la clé que le core utilise déjà pour ses liens Télécharger/Voir
  (`AttachmentModel.download`).
- **Réponses du point d'entrée** : `200 application/pdf` (converti une fois, puis servi depuis le cache) ; `404`
  conversion désactivée ; `403` pas de session ou clé d'un autre compte ; `413` pièce au-delà de `max_size_mb` ; `503`
  Gotenberg injoignable (nom non résolu, connexion refusée ou délai de connexion dépassé) ; `502` pièce illisible en IMAP,
  erreur HTTP de Gotenberg, PDF invalide ou conversion plus longue que `timeout`. Le client n'affiche qu'un texte fixe par
  statut (`404`/`503` « Conversion indisponible », `413` « Fichier trop volumineux pour l'aperçu », autre « Conversion
  impossible ») ; le
  détail (message cURL/IMAP) part au journal Tachyon (`PLUGIN[WARNING]: attachment-preview: …`).
- **Fichiers** : `index.php` (`AttachmentPreviewPlugin`), `lib/Preview.php` (fonctions pures : extensions par défaut,
  lecture du réglage, choix du rendeur, clé de cache), `attachment-preview.js` (overlay, rendeurs, clavier, préchargement),
  `attachment-preview.css`, `langs/{en,fr}.json` (`UseLangs(true)`, clés `ATTACHMENT_PREVIEW/*`), `LICENSE`,
  `tests/PreviewTest.php`.
- **Capture du clic** : un clic simple sur `.attachmentsPlace .attachmentItem` ouvre l'aperçu. La case de sélection, le
  bouton calendrier, le mode sélection, les clics modifiés (Ctrl/⌘/Maj/Alt) et les clés PGP gardent le comportement du core.
  Le second clic d'un double clic (qui tombe sur le fond tout juste affiché) ne ferme pas l'aperçu.
- **Clavier** : `Échap` ferme, `←` / `→` précédent / suivant, `Tab` reste dans la boîte de dialogue (`role=dialog`,
  `aria-modal`) ; les raccourcis du core sont neutralisés tant que l'aperçu est ouvert. À la fermeture, le focus revient à
  la pièce qui l'a ouvert. Quitter le message (changement de hash) ferme l'aperçu.
- **Préchargement** (réglage `prefetch`, actif par défaut) : à l'affichage d'un message, ses pièces convertibles sont
  converties en arrière-plan (3 requêtes à la fois, une fois chacune par page, en pause quand l'onglet est caché, seulement
  sous `max_size_mb`) et le PDF arrive dans le cache du navigateur ; jusqu'à 5 aperçus d'images sont annoncés par
  `<link rel="prefetch">`. L'aperçu s'ouvre alors instantanément. Erreurs silencieuses (`console.debug`).
- **Vignettes** (même interrupteur que `prefetch`) : la première page de chaque PDF joint (≤ 10 Mo, `THUMB_MAX_MB`) est
  dessinée par pdf.js dans la zone d'icône de la pièce (`.attachmentIcon.ap-has-thumb > img.ap-thumb`, JPEG en `data:` :
  la CSP du core refuse les images `blob:`), deux à la fois, une fois par pièce et par chargement de page. pdf.js
  6.4.299 (build legacy, Apache-2.0) est embarqué dans `vendor/pdfjs/` et servi par le plugin à
  `?/AttachmentPreview/pdfjs/<version>/<fichier>` (utilisateur connecté, liste blanche de deux fichiers), même origine
  comme l'exige la CSP. Les images gardent la vignette du core. Un échec laisse l'icône du type.
- **Fenêtre Nouveau message** (0.9) : un fichier joint dans « Nouveau message » du core
  (`#V-PopupsCompose .attachmentList`) a le même aperçu dès la fin de son envoi (`complete()` et `tempName()` du
  `ComposeAttachmentModel` du core) : un clic sur sa puce l'ouvre, `←` / `→` passent d'un fichier joint à l'autre, `Échap`
  ne ferme que l'aperçu (phase de capture : la fenêtre reste ouverte), la `×` de la puce retire toujours le fichier ; un
  fichier en cours d'envoi ou en erreur n'ouvre rien. À la fin de l'envoi, sa conversion démarre (préchargement) et les
  PDF et images reçoivent une vignette dans la puce. La clé reprend le format RawKey du core pour ces fichiers
  (`{fileHash: tempName, fileName, mimeType, accountHash}`, JSON en base64url). Le core ne les sert qu'en pièce à
  télécharger (`Raw/Download` : un PDF dans un `<iframe>` devient un téléchargement), d'où `?/AttachmentPreview/file/<RawKey>/`
  (`…/download` pour Télécharger) : affiché seulement pour `Preview::inlineType()` (images matricielles, PDF, audio/vidéo ;
  tout `text/*` en `text/plain` ; SVG et HTML refusés, `403`), type tiré du nom de fichier, `X-Content-Type-Options: nosniff`,
  `403` pour la clé d'un autre compte ou d'un message, `404` pour un fichier disparu. La conversion lit une telle clé dans
  le stockage de fichiers du core au lieu d'IMAP.
- **Cache JS** : bundle indexé par `NAME@VERSION` → incrémenter `VERSION` dans `index.php` à chaque modification du js ou du css.

## Rendeurs

Le premier rendeur dont `accepts(a)` est vrai gagne (`a` = l'`AttachmentModel` du core).

| Rendeur | Accepte | Affiche |
|---|---|---|
| `image` | `fileType` `image` | `<img class="ap-image">` depuis `a.linkPreview()` |
| `pdf` | extension `.pdf` | `<iframe class="ap-frame">` depuis `a.linkPreview()` (visionneuse PDF du navigateur) |
| `media` | `fileType` `audio` / `video` | `<audio>` / `<video controls>` depuis `a.linkDownload()` |
| `text` | `fileType` `text`, `code`, `eml` | `<iframe class="ap-frame ap-frame-text">`, `ViewAsPlain` du core |
| `conversion` | Gotenberg activé et extension dans `convert_extensions` | requête `?/AttachmentPreview/<RawKey>/`, puis `<iframe>` du PDF ; panneau d'erreur selon le statut HTTP |
| `none` | tout le reste | panneau « Pas d'aperçu pour ce type de fichier » + Télécharger |

Pour `pdf` et `conversion`, seule l'extension finale compte : le `fileType` du core vient du `Content-Type` de
l'expéditeur, donc `facture.pdf.exe` envoyé en `application/pdf`, ou un `.exe` envoyé avec un type Word, tombe sur `none`.
Même règle côté serveur dans `Preview::rendererFor()`.

### Ajouter un rendeur

```js
// dans le js de votre propre plugin, chargé après attachment-preview
window.attachmentPreview.renderers.unshift({
	name: 'markdown',
	accepts: a => 'md' === String(a.fileNameExt).toLowerCase(),
	link: a => a.linkDownload(),           // URL de « Ouvrir dans un onglet » ; false masque le bouton
	render: async (a, container, status) => {
		status('Chargement…');             // change le texte d'attente
		const text = await (await fetch(a.linkDownload(), { credentials: 'same-origin' })).text();
		const pre = document.createElement('pre');
		pre.textContent = text;
		container.appendChild(pre);        // le conteneur reste caché jusqu'à la résolution de la promesse
	}
});
```

Une promesse rejetée affiche le panneau « Pas d'aperçu » (ou un message de conversion pour `conversion`). API publique :
`window.attachmentPreview = { open(list, index, opener), close(), renderers, rendererFor(a) }`.

## Option Gotenberg

Admin → Extensions → attachment-preview :

| Réglage | Défaut | Rôle |
|---|---|---|
| `gotenberg_enabled` | non | Désactivé : les fichiers Office tombent sur le rendeur `none` (téléchargement seul) |
| `gotenberg_url` | `http://gotenberg:3000` | Joignable depuis le serveur du webmail seulement |
| `max_size_mb` | 25 | Au-delà : « Fichier trop volumineux pour l'aperçu » (413), rien n'est envoyé à Gotenberg |
| `timeout` | 60 | Durée maximale de conversion en secondes (minimum 5) ; la connexion est bornée à 3 s, en dur |
| `convert_extensions` | doc docx … md (voir `Preview::defaultExtensions()`) | Séparées par des espaces ; vide = liste par défaut |
| `prefetch` | oui | Conversion en arrière-plan et annonce des images à l'affichage d'un message |

Les réglages sont stockés dans `<data>/_data_/_default_/configs/plugin-attachment-preview.json`.

Docker compose (recommandé) : un service `gotenberg` sur un réseau `internal: true` partagé avec le conteneur du webmail,
aucun port publié, `no-new-privileges`, limites mémoire et processus :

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

Sans compose : `docker run --rm -p 127.0.0.1:3000:3000 gotenberg/gotenberg:8` et `gotenberg_url` =
`http://127.0.0.1:3000` (ou l'adresse de l'hôte vue depuis le conteneur du webmail). **Le garder local** : Gotenberg n'a
aucune authentification, et LibreOffice/Chromium ne doivent pas joindre Internet (pixels de suivi, SSRF).

## Sécurité

- **Contrôle de la clé** : le point d'entrée décode la RawKey avec `decodeRawKey()` du core et refuse (403) si son
  `accountHash` n'est pas celui du compte connecté. La pièce est lue en IMAP avec la session de l'utilisateur
  (`MessageMimeStream`) ; le plugin ne lit jamais un chemin de fichier venu de la requête.
- **Aucun port public** pour Gotenberg (voir plus haut). Le nom de fichier envoyé à Gotenberg est assaini ; seule son
  extension compte.
- **Dossier de cache** : `<data>/_data_/_default_/cache/attachment-preview/<sha1(RawKey)>.pdf`, mode 0700, écrit via un
  fichier `*.part` unique puis renommé. Il est vidé avec le reste du cache du core.
- **Cadres** : les rendeurs PDF, texte et conversion utilisent des `<iframe>` de même origine. Sinon le core envoie
  `X-Frame-Options: DENY` sur chaque réponse ; le hook `main.content-security-policy` du plugin ajoute donc
  `frame-ancestors 'self'` **quand l'admin n'en a défini aucun** : l'encadrement par toute autre origine reste bloqué. Un
  `frame-ancestors` défini par l'admin dans `security.content_security_policy` n'est pas touché (il doit alors autoriser
  `'self'`). En mode debug du core, la CSP part en Report-Only : plus aucun en-tête anti-encadrement pendant le debug.

## Limites

- Pas de pagination ni de vignettes de pages dans l'aperçu : la visionneuse PDF du navigateur pagine.
- Durée de conversion bornée par le réglage `timeout` ; un document plus lent donne « Conversion impossible ».
- Le préchargement télécharge le PDF converti complet de chaque pièce convertible d'un message affiché (voulu : ouverture
  instantanée) ; désactiver `prefetch` sur une connexion lente.
- Cache sans limite de taille ni expiration ; des fichiers `*.part` orphelins peuvent rester si PHP meurt entre l'écriture
  et le renommage.
- Après un clic dans un cadre PDF ou texte, le clavier appartient au cadre (la visionneuse PDF de Chrome est inaccessible
  depuis la page) : `Échap` et les flèches remarchent après un clic sur la barre du haut.
- Si la vue brute du core échoue, les rendeurs `pdf` et `text` affichent un cadre blanc, pas le panneau « Pas d'aperçu »
  (une iframe ne signale pas d'erreur).
- Mode debug : voir Sécurité (CSP en Report-Only).
- Conversions éprouvées : un `.docx` minimal généré (test de bout en bout) et un jpeg forcé dans Gotenberg ; aucune pièce
  Office réelle n'était présente dans la boîte pendant le développement.

## Montée de version : à revérifier

Après une montée du core : `AttachmentModel.download`, `linkPreview()`, `linkDownload()`, `fileType`, `fileNameExt` ; le
balisage des pièces `.attachmentsPlace .attachmentItem`, `.checkboxAttachment`, `.attachmentCalendar`, `.selection-mode` ;
la vue `V-MailMessageView` et son `listAttachments` ; `rl.pluginSettingsGet`, `rl.i18n`, `window.ko` ; côté serveur
`Manager::RunAdditionalPart` (`addPartHook`), `Actions::decodeRawKey`, `MailClient::MessageMimeStream`,
`Account::ImapConnectAndLogin`, `getAccountFromToken`, le hook `main.content-security-policy` et `CSP::get/add`,
`Property` / `PluginPropertyType`. Puis les tests unitaires (`tests/`).

## Installation

Copier le dossier `attachment-preview` du [zip de la version](https://github.com/remmmi/tachyon-plugins/releases)
(fichiers du plugin seuls, sans `tests/`) dans le dossier des plugins de Tachyon (`data/_data_/_default_/plugins/` pour
une installation standard), puis activer **Attachment Preview** dans *Admin → Extensions*. Depuis un clone du
[dépôt](https://github.com/remmmi/tachyon-plugins), copier le dossier `attachment-preview/` ; cloner hors du dossier de
données de Tachyon, qui remplace le dossier du plugin quand on le réinstalle depuis l'admin. La conversion des documents
Office reste coupée tant que Gotenberg n'est pas en place (voir l'option Gotenberg).

## Signaler un bug

Bugs et questions : https://github.com/remmmi/tachyon-plugins/issues

## Licence

AGPL-3.0, comme le core : voir [LICENSE](LICENSE).
