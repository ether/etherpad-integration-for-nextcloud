# Etherpad Nextcloud Plugin Architecture

SPDX-License-Identifier: AGPL-3.0-or-later

## Goal

The `etherpad_nextcloud` app integrates Etherpad for `.pad` files in Nextcloud with a native-viewer-first approach.
Etherpad is the editing source of truth; the `.pad` file acts as binding storage and snapshot container.

## Core Components

- `lib/Service/BindingService.php`
  - Manages the central DB table `ep_pad_bindings`.
  - Owns mapping `file_id <-> pad_id` and states (`active`, and `pending_delete` for a file deleted for good whose pad has yet to go).
  - Hands a row out as a `Binding`.
  - Only managed internal pads are bound. External pads are represented solely by `.pad` frontmatter and snapshots.
- `lib/Service/RestoreService.php`
  - A pad from the file's own snapshot where the file has none: back from the trash without a row, or with a pad Etherpad lost (`RestoreFromTrashListener`), and the recovery an open offers (`PadLifecycleController`; see Trash/Restore).
- `lib/Listeners/GoneFilesListener.php`
  - Marks the rows of files deleted for good (see "Files gone for good").
- `lib/Service/GoneFileSweep.php`, `lib/BackgroundJob/GoneFileSweepJob.php`
  - Every five minutes, deletes the pads of files deleted for good (see "Files gone for good").
- `lib/Service/EtherpadClient.php`
  - Adapter for Etherpad HTTP API (pad create/delete/session/read-only/export).
- `lib/Service/PadFileService.php`
  - Parser/serializer for `.pad` v1 (YAML + snapshot body).
  - Revision metadata and snapshot body structure (`[TEXT]`, `[HTML-BEGIN]`, `[HTML-END]`).
- `lib/Service/PadSessionService.php`
  - Session-cookie flow for protected GroupPads.
- `lib/Service/PadTypePolicy.php`
  - Which pad types the instance offers (both enabled by default).
  - Guards creation only; existing pads of a disabled type keep working.
  - Resolves a template's access mode to an enabled one instead of failing.
- `lib/Service/ConsistencyCheckService.php`
  - Optional admin integrity scan: rows whose file is gone, and among them the vanished ones (see "Admin Integrity Check").
- `lib/Controller/ViewerController.php`
  - Compatibility redirect adapter:
    - resolves `.pad` path/id to stable Nextcloud files viewer URL.
- `lib/Controller/PublicViewerController.php`
  - Public-share API (`open`, `content`), behind Nextcloud's check of the share and its password.
- `lib/Controller/PublicShareRedirectController.php`
  - Compatibility redirect adapter (`/public/{token}` -> `/s/{token}` with file selection). Looks at no share: the share page checks the token and asks for a password.
- `lib/Controller/EmbedController.php`
  - Minimal embed entrypoints for trusted same-site / trusted-origin integrations.
  - Renders blank embed/open and embed/create pages with route-specific CSP `frame-ancestors`.
- `lib/Controller/PadCreateController.php`, `lib/Controller/PadSessionController.php`, `lib/Controller/PadLifecycleController.php` (all extend `AbstractPadController` for the shared deps + helpers)
  - The `.pad` API surface split along three concerns: create-side endpoints, open/init/meta endpoints, and lifecycle/sync endpoints. Public URL paths (`/api/v1/pads/…`) are stable; only the internal controller class differs per route.
  - For protected pad opens, `PadSessionController` answers through `PadResponseService::openResponse()`, which sends the Etherpad session's `Set-Cookie` beside Nextcloud's own cookies (see "Cookie Header Model").

## Frontend Build

Frontend code is authored as ES modules in `src/` and built with Vite into
checked-in runtime assets in `js/`.

- Build entrypoints are defined in `vite.config.js`:
  - `src/viewer-init.js`
  - `src/public-share-main.js`
  - `src/embed-main.js`
  - `src/embed-create-main.js`
  - `src/admin-settings.js`
- Shared browser/Nextcloud helpers live in `src/lib/`.
- Nextcloud loads the viewer registration with `Util::addInitScript(...)` before the Viewer starts. The handler carries the component itself rather than a loader for it: the Viewer assigns its Mime mixin onto what it is given and registers it under `component.name`, and a function takes neither.
- `@nextcloud/viewer` 1.x declares a Vue 2 peer although its registration binding imports no Vue. The narrow `package.json` override lets that framework-free binding coexist with the Vue 3 peer used by the build tooling without weakening npm's handling of unrelated peers.
- Blank embed templates load their built bundles explicitly.
- After editing `src/`, run `npm test` and `npm run build` before deployment.

## Persistence Model

- DB table `ep_pad_bindings` (migration: `lib/Migration/Version000001Date20260304222000.php`)
  - `file_id`
  - `pad_id`
  - `access_mode`
  - `state`: `active`, or `pending_delete` once the file was seen deleted for good (see "Files gone for good")
  - `deleted_at`: when the file was seen deleted for good; set only in `pending_delete`
  - `created_at`
  - `updated_at`: the last change, and for a row in `pending_delete` the last try at its pad
  - stores internal managed pads only; external `ext.*` rows from earlier development versions are removed by `Version000003Date20260512230000`
- `.pad` file
  - Frontmatter: format, binding metadata, state, export metadata.
  - Body: text and HTML snapshot.
  - For external pads, frontmatter (`pad_origin`, `remote_pad_id`, `pad_url`) is the source of truth and no DB binding exists.
- Snapshot helpers
  - `PadFileService::withExportSnapshot(...)` constructs updated `.pad` content for snapshot writes.
  - `PadFileLockRetryService::putContentWithSyncLockRetry(...)` persists that content to the Nextcloud file.
  - Stored snapshots are read by restore, by the forced-sync comparison, and by an open that may write and the sync to tell whether Etherpad has lost the pad (`ManagedPadLifecycle::howLost()`, `isMadeAnew()`); the read-only viewer uses them only for a pad another Nextcloud keeps, whose server this one cannot always ask (see `LivePadHtmlFetcher`).

## Main Flows

### 1) Create

Every way a `.pad` file comes to name a pad - with a binding row unless the pad is on another server - and what a failure leaves. Order and cleanup follow from two questions: whose is the file, and what may a failed attempt leave behind? A create owns the file it made, so it writes the file before the row, and its cleanup takes the pad and - once the binding write began - a row naming it, where the pad was made (`PadCreationService::writeAndBind()`), then the file. A file the user had before is not the attempt's to delete: a first init writes the row before the file, and a failure keeps a row naming its pad for the next open to finish; a restore keeps the file it has, and what it takes back turns on whether its write landed. A file Nextcloud made for the picker is the create's while it is as the claim left it: a template's file takes the create's step, the blank entry's and a type tile's the first init's. A pad that was there before - a legacy Ownpad file's - is never taken down.

| Way | Entry | The file | Order | A failure leaves |
|---|---|---|---|---|
| Blank create | `POST /api/v1/pads` (`PadCreationService::create()`), `POST /api/v1/pads/create-by-parent` (`createInParent()`) | made by the create | file, pad, document, row (`writeAndBind()`) | the pad, and a row naming it once its write began, go (`writeAndBind()`), then the file (`ClaimedFileWriter::deleteIfUnchanged()`) |
| From a template, through the API | `POST /api/v1/pads/from-template` (`createFromTemplate()`) | made by the create | file, pad seeded (`ManagedPadLifecycle::provisionSeeded()`), document, row (`writeAndBind()`) | `materializeTemplateInto()` takes down the pad, and its row by the same rule, then the file goes |
| From a template, in Files | Nextcloud's template picker (`FileCreatedFromTemplateListener` → `materializeTemplateInto()`) | Nextcloud's, made before the event | pad seeded, document, row | the pad and its row go as above; the file, unless written meanwhile, is emptied and, once that write returned, made a blank pad; when no pad type is enabled or no API address or key is saved, it is removed instead while it is as the create left it; one that cannot be claimed stays as Nextcloud copied it ([templates.md](templates.md)) |
| Blank entry and the app's own type tiles, in Files | the same listener → `PadBootstrapService::initializeMissingFrontmatter()` | Nextcloud's | pad, row, document | as a first open; the file is removed while it still reads as empty when no pad type is enabled or no API address or key is saved, and stays where its id cannot be read |
| First open of an empty `.pad` | `POST /api/v1/pads/initialize`, `initialize-by-id` (`initializeMissingFrontmatter()`) | the user's | pad, row, document | a row naming the pad keeps it, and the next open writes the file (`ProvisionedPadRollback::discardUnlessBoundToFile()`) |
| Legacy Ownpad file | its first open (`PadLegacyMigrationService`) | the user's | row, document - no pad is made; for a pad on another server, the document only, as an external pad; the document through the claim on the shortcut as it was read | a file with a row for another pad is refused before any write; a file that no longer holds the shortcut, or that another write holds locked, is not written, and a row made for it - by this migration or an earlier one of the file - goes again where the file names another pad by then; after another failure the row stays, for the next open to finish; for a pad on another server no row, and the next open migrates again; nothing goes in Etherpad ([legacy-ownpad-migration.md](legacy-ownpad-migration.md)) |
| External pad | `POST /api/v1/pads/from-url` (`createFromUrl()`) | made by the create | file, with external frontmatter and an optional text snapshot | the file goes; the app owns nothing on the other server |
| External pad, in Files | the app's external tile in Nextcloud's template picker (`FileCreatedFromTemplateListener`) | Nextcloud's, made before the event | document, written by the file's id once the remote pad is fetched | the file goes, unless written meanwhile; one that cannot be claimed stays |
| Restore onto a new pad | a restore without a row or whose pad is lost, `POST /api/v1/pads/recover-from-snapshot/{fileId}` (`RestoreService::restoreOntoNewPad()`) | the user's, naming the old pad | pad seeded, row claimed, document | the new pad and the claim taken back - unless the write landed, and the new pad is kept, or the file cannot be read after it, and the row goes while the new pad stays as perhaps its last whole copy ("The replacement" under Trash/Restore) |

Every cleanup is best-effort, and keeps what it cannot account for: a file whose content is not what the create wrote, or cannot be read; a pad a row may still name, where the binding table does not answer or the row is no longer the create's; a pad or group whose removal Etherpad does not confirm - each with a line in the log. A pad left over is only wasted; one taken on a guess may be somebody's. A template event without a user empties its file as handed over, as without a user it cannot be found again by its id. A file whose id cannot be read stays as it is, and its create fails.

In a folder shared from another Nextcloud (`FederatedShare`) only the external ways name a pad here, as that Nextcloud keeps the folder's pads: the blank create and the create from a template answer `409` before their file is made (`PadFileCreator`), the first open and `recover-from-snapshot` before a pad is made, a restore from the trash makes none, the picker's blank entry and type tiles leave the file empty, and a template's copy is emptied.

A create refuses a pad type the admin switched off (`PadTypePolicy`); a template, a blank entry and a first open fall back to the other type. The check sits in those paths rather than in `PadBootstrapService::provisionPadId()`, which also serves existing files.

### 2) Open (authenticated)

Primary flow (native viewer):

1. On an authenticated Files route, Nextcloud's own Viewer action opens the file: `src/viewer-init.js` registers the `.pad` MIME type through `@nextcloud/viewer` before the Viewer starts, and the app contributes no file action of its own.
2. `src/viewer-main.js` resolves Etherpad open data via API:
   - preferred: `POST /api/v1/pads/open-by-id` (`fileId`, CSRF `requesttoken`)
   - fallback: `POST /api/v1/pads/open` (`file`, CSRF `requesttoken`) if no stable `fileId` is available
3. `PadSessionController` validates frontmatter/binding and resolves secure open URL:
   - `protected`: session URL via `PadSessionService`
   - external: a file with a row is refused, as its text names another pad than the row's. Otherwise validate the stored external URL and return it as the open target; `content_url` is the live read-only view the client shows, with a link to the pad
   - `public`: direct/read-only URL as appropriate
4. For protected pads, response includes one Etherpad session `Set-Cookie` header.
5. Legacy app routes (`/apps/etherpad_nextcloud`, `/by-id/{fileId}`) redirect into the same native files viewer URL.
6. An open that may write asks Etherpad whether it has lost the pad (`ManagedPadLifecycle::howLost()`), before any address or session. Each question waits three seconds at most - the revision count, and for a pad at revision 0 its text - so a slow Etherpad costs an open seconds, not `EtherpadClient`'s full 15 s; a public pad needed no call to Etherpad to open before:
   - Lost is no pad under that id - for a protected pad, whose session would open nothing, or for a public pad whose file holds saved content: a snapshot past a pad's first revision (`snapshot_rev` above 0), or any text - a file made from a template by 1.1.0-beta.1 holds its content at `snapshot_rev: 0` - or one without a single revision while the file holds saved content, whose text is not the text the file saved: a public pad is reachable by its address, and Etherpad makes it anew when someone visits it, with its default text and the visitor as its author. A pad at revision 0 holding the saved text had its history cut short in Etherpad, and is not lost; one an admin made anew through the API with other text counts as made anew, and the recovery leaves it in place. So is a pad whose history was cut short after edits that never reached the file: it cannot be told from one made anew, so an open offers a new pad from the file and a restore makes one at once, while the pad with the newer text stays in Etherpad, its id in the log. Cutting a pad's history to revision 0 does not suit the file's revision count anyway: the sync goes by it. A public pad with nothing saved in its file, an Ownpad link to a pad nobody opened yet say, Etherpad makes on the first visit as ever. A pad merely behind the snapshot is not lost, since files a restore in 1.1.0-beta.1 left kept the old pad's revision count. Every way that seeds a new pad with content - a restore, a recovery, a pad made from a template - records the revisions seeding left as the file's `snapshot_rev` (`ManagedPadLifecycle::provisionSeeded()`), so such a file counts as holding saved content from the start, before its first sync.
   - Only a definite answer stops the open (`ManagedPadLifecycle::isKnownLost()`): Etherpad slow, silent or refusing the question opens the pad as before, with a line at `debug`, and whatever is wrong with Etherpad shows there; any other fault of the check itself opens it too, with a line at `warning`, since the check is then not doing its job. A public pad whose file holds nothing saved is not asked about at all: it cannot be lost.
   - A lost pad answers `pad_missing` (`PadLostException`); the viewer and the embed page offer to make a new pad from the file's content (`POST /api/v1/pads/recover-from-snapshot/{fileId}`). That asks Etherpad again and takes the path a restore takes for a row whose pad is gone (`RestoreService::recoverFromSnapshot()` → `replaceLostPad()` → `restoreOntoNewPad()`): a new pad from the snapshot, the row moved onto it, the file naming it. The lost pad, or the empty one Etherpad made anew, is left alone. No other way of making a pad is added.
   - A reader, who could not make a new pad, is not asked, and is shown what the pad server has. A public share that may write answers the same, without the code: only the file's owner can make the new pad. The endpoint refuses whoever may not change the file with `403`, before Etherpad is asked.
   - What a replacement that fails leaves behind: "The replacement" under Trash/Restore.
   - Nor does a sync write a pad Etherpad made anew over the file: one without a single revision, with other text than the file saved, is refused with `pad_missing` (see "Sync"), and the file keeps its content for the new pad. Once someone writes into the pad made anew, a viewer already open when Etherpad lost the pad syncs on leaving as ever, and writes what Etherpad then has into the file: a pad holding a revision cannot be told from one merely behind the snapshot. Not while a new pad is made from the file, though: see "The replacement" under Trash/Restore.
   - An older version of the file still names the lost pad, and opening it after the recovery is refused as a mismatch.
   - Logged once a minute for each file (`ApiErrorLog`), as a refusal is.
7. The viewer and the embed page wait 60 s for an open, so that the server's answer normally comes first even when Etherpad hangs; `OPEN_TIMEOUT_MS` in `src/lib/pad-open-flow.js` says which calls that covers and which case it does not.
8. The viewer shows the pad inside a small page of its own (`src/lib/pad-frame-srcdoc.js`), whose `frame-src` names the pad's origin alone, on top of the policy of Nextcloud's page. An Etherpad that redirects to another host therefore does not load in the viewer, even where Nextcloud allows that host.

### 2b) Open (trusted embed integration)

Primary flow (minimal blank embed page):

1. External same-site / trusted-origin host loads `GET /apps/etherpad_nextcloud/embed/by-id/{fileId}` inside an iframe.
2. `EmbedController::showById` validates:
   - logged-in Nextcloud user
   - accessible `.pad` file by stable `fileId`
3. `templates/embed.php` loads the Vite-built bundle for `src/embed-main.js` explicitly because blank layouts do not rely on Nextcloud asset collector injection.
4. `src/embed-main.js` calls `POST /api/v1/pads/open-by-id` same-origin with CSRF token baked into the template.
   - because blank layout does not inject the normal `OC.requestToken` bootstrap
   - and this Nextcloud version exposes no public `OCP\...` CSRF-token service for that template use-case
   - `EmbedController` therefore passes the encrypted token manually from the internal CSRF token manager
5. On `code: missing_frontmatter`, the embed page retries once after `POST /api/v1/pads/initialize-by-id/{fileId}`.
6. As soon as `open-by-id` returns `url`, the iframe `src` is set to the Etherpad target.
7. Syncing starts once the pad is open; the page listens to its host from the start. What it answers without a pad: `docs/api-reference.md`, the host message contract.

Trusted host integration details:

- Embed routes use route-specific `frame-ancestors`: Nextcloud's own origin plus admin setting `trusted_embed_origins`.
- `src/embed-main.js` accepts host messages only from:
  - `window.location.origin`
  - configured trusted embed origins
- Supported host messages:
  - `epnc:host-visible`
  - `epnc:host-hidden`
  - `epnc:host-before-close`
  - `epnc:host-sync-now`
- Close handshake:
  - host sends `epnc:host-before-close`
  - embed replies with `epnc:sync-flush-started`
  - then `epnc:sync-flush-finished` or `epnc:sync-flush-failed`
  - host should wait briefly for that ack before unmounting the iframe

### 2c) Create (trusted embed integration)

Primary flow (minimal blank create launcher page):

1. External same-site / trusted-origin host loads `GET /apps/etherpad_nextcloud/embed/create-by-parent/{parentFolderId}?name=...&accessMode=...` in an iframe.
2. `EmbedController::createByParent` validates:
   - logged-in Nextcloud user
   - `parentFolderId` as a whole number above 0

   A page refused here carries no script, so its host is told nothing. The folder is therefore left to step 5.
3. `templates/embed-create.php` loads the Vite-built bundle for `src/embed-create-main.js` explicitly in blank layout.
4. `src/embed-create-main.js` shows an error and creates nothing when opened as a top-level page. Embedded, it reads `name` and `accessMode` from the launcher URL, validates them client-side, and calls `POST /api/v1/pads/create-by-parent` same-origin with CSRF token from the template. `frame-ancestors` checks the origins around the page, not who asked: script in content framed under a Nextcloud page on the same site can navigate its own frame to this URL and create a pad.
   - the token is injected manually for the same reason as embed-open: blank layout has no automatic `OC.requestToken` bootstrap
5. `PadCreateController::createByParent` performs server-side validation of `name`, `accessMode`, and the writable target folder before creating the `.pad` file and binding.
6. Before redirecting, `src/embed-create-main.js` posts the host page one of two structured events so the surrounding UI can react without scraping the iframe DOM:
   - `epnc:create-succeeded` — payload `{embed_url, file_id, pad_id, access_mode}`. Fires once on the success path, immediately before the iframe self-redirects to the embed-open URL.
   - `epnc:create-failed` — payload `{reason, status, message, code, retryable}`. Fires on any error of the launcher while embedded; a top-level page has no host to tell and only shows the error. `reason` is one of:
     - `'invalid'`: client-side validation failed; nothing was sent.
     - `'conflict'`: a `409`: a name taken, which has no `code`, a file that changed while its pad was set up (`code` `pad_file_changed`), or a folder shared from another Nextcloud (`code` `on_federated_share`), refused before a file is made.
     - `'server'`: refused with any other 4xx, by this app or by a proxy before it, so nothing was created; or failed by this app with a 5xx of its own, which it rolls back as far as it can; or a success the page cannot use: the pad exists, and `status` is `null`.
     - `'network'`: no answer from this app (see "Errors of the API"), so the pad may have been created anyway. `status` carries what came, if anything, and the message says to look in the folder before trying again.

     `code` and `retryable` are the server's (`docs/api-reference.md`), `null` and `false` without them: `retryable` says the same create may work later, a locked folder say. A `429` works later too, without `retryable`: its `status` says so.
   The create has no client-side time limit, as it writes: a slow create is not a failed one, and the page reports nothing until the server or a proxy answers. A host that stops waiting on its own must assume the pad may still be created.
   The inline error rendering inside the iframe is unchanged — `postMessage` is purely additive for hosts that want to act on the outcome. It reaches only Nextcloud's own origin and the trusted embed origins.
7. On success the launcher redirects itself to the returned `embed_url`, after which the normal embed-open flow takes over.

### 3) Open (public share)

Primary flow (native viewer):

1. Public share routes stay on Nextcloud share URL (`/s/{token}`).
2. Public folder shares use Nextcloud Files Sharing's own file action. A public single-file `.pad` share explicitly opens `/`, the share root, through the Viewer after registration. Existing app compatibility links hand their `path` and `files` selection to the Viewer once after the redirect.
3. `src/viewer-main.js` detects public share context and resolves open data via:
   - `GET /api/v1/public/open/{token}?fileId=...` where the Viewer knows an id, `?file=...` otherwise - one locator, never both. See "Naming the file in a public share" in `docs/api-reference.md`.
4. Same open-target rules apply:
   - read-only share: this app's read-only view for a protected pad, Etherpad's read-only URL for a public one
   - editable share: regular URL/session
5. For protected share-open flows, session bootstrap uses one explicit `Set-Cookie` header, sent as for a signed-in open (see "Cookie Header Model").
6. Compatibility route `/apps/etherpad_nextcloud/public/{token}` redirects to native share route `/s/{token}`, which checks the token and asks for a share's password.

## Cookie Header Model

- Cookie construction is centralized in `PadSessionService` (`buildSetCookieHeader()`).
- We intentionally use explicit attributes required for Etherpad iframe sessions across subdomains:
  - `Domain`
  - `Secure`
  - `SameSite=Lax`, or `None` where `etherpad_session_cookie_samesite` says so
- Domain source: `etherpad_cookie_domain` and `etherpad_cookie_domain_configured` in `docs/api-reference.md` ("App Config Keys"), decided by `CookieDomainPolicy`
- Current app-level contract:
  - one custom Etherpad `Set-Cookie` line per protected-open response
  - no additional app-level custom cookies on these same responses
- The line goes out through `CookieHeaders` (`lib/Http/CookieHeaders.php`), beside the cookies Nextcloud sends in the same answer, never as one of the response's headers. Nextcloud sends those with PHP's `header()`, which replaces every `Set-Cookie` sent before it: the session cookie and its passphrase that Nextcloud gives a visitor who comes without a session, and the renewal of a remembered login. `PadResponseService::openResponse()` and the public open send it once the answer stands, so an open that fails leaves no session in the browser. A further cookie of the app's own would go the same way; a unit test holds every other class under lib to sending no `Set-Cookie`.

### 4) Sync

1. Frontend (`src/viewer-main.js`) triggers periodic sync while a pad is open in native viewer, each marked `periodic=1`.
2. Trusted embed flow (`src/embed-main.js`) runs the same snapshot sync contract:
   - interval sync while visible, marked `periodic=1`
   - flush on `visibilitychange`
   - flush on `pagehide`
   - extra flush triggers via trusted host messages
   - A flush on leaving (`keepalive`) goes at once, beside a running sync, and the events of one leaving share it; a forced flush asked for while a sync runs is replayed after it, to the URL it was asked for, unless the request in flight is itself forced to that URL (`src/lib/pad-sync.js`).
3. `PadLifecycleController::syncById` fetches revision state from Etherpad - except for a timed sync (`periodic=1`) that cannot claim the file for half the interval (`RecentSyncs`): it answers `status=deferred` and reads nothing.
   - One sync of a file at a time, from reading the file to writing it (`PadSyncLock`, through Nextcloud's locking provider): two that overlap ask Etherpad and write in no set order, and the slower one can put its older revision over the newer. A second sync waits for the first, about three seconds at most, then reads what it wrote; one that waits in vain answers `status=locked`. A restore onto a new pad holds the same lock (see "Trash/Restore"). With `filelocking.enabled` false syncs overlap. Nextcloud lets go of the lock at the end of a request, after a fatal error too; a request killed hard while it holds the lock leaves the file's syncs answering `locked`, and its restores onto a new pad failing, until the provider drops it: Redis once [`filelocking.ttl`](https://docs.nextcloud.com/server/stable/admin_manual/configuration_server/config_sample_php_parameters.html#filelocking-ttl) has passed, the database at a background cleanup after that, APCu after a day whatever `filelocking.ttl` says, Memcached not by itself.
4. `.pad` snapshot is updated only when the upstream snapshot actually differs.
   - `force=1` requests an immediate upstream re-check, but unchanged snapshots are still not rewritten.
   - A forced sync writes a pad behind the snapshot too when its content differs: files a restore in 1.1.0-beta.1 left kept the old pad's revision count, and only this brings them up to date. Not a pad Etherpad made anew in place of the file's - without a single revision, with other text than the file saved (`ManagedPadLifecycle::isMadeAnew()`, the rule the open goes by): its default text written over the file would leave the saved content to the file's versions, and the open would no longer find the pad lost and offer a new pad from the file. The sync answers `pad_missing` instead, as the open does, and writes nothing.
   - Snapshot writes are built via `PadFileService::withExportSnapshot(...)` and persisted via `PadFileLockRetryService::putContentWithSyncLockRetry(...)`.
   - Right before each write of a pad's snapshot - the ones after a wait for the file's lock too - its row is asked again (`BindingService::assertConsistentMapping()`, through `PadFileLockRetryService::putContentWithSyncLockRetry()`): with `filelocking.enabled` false the sync lock holds nothing, and a recovery may have moved the row onto a new pad and written the file for it while Etherpad was asked, or while the sync waited. The old pad's text written over that would leave file and row naming two pads.
5. External pads are synced as text only (no HTML import).
   - They are selected by `.pad` frontmatter, not by `ep_pad_bindings`.
6. Write-lock handling:
   - short bounded retry around the sync's read of the `.pad` and its snapshot write (`150ms`, `300ms`, `600ms`)
   - if still locked, API returns `status=locked` and `retryable=true`
7. Revision-based status check is still exposed for programmatic use:
   - `GET /api/v1/pads/sync-status/{fileId}` compares `snapshot_rev` with `current_rev`.
   - `POST /api/v1/pads/sync/{fileId}?force=1` can be invoked to trigger an immediate snapshot write.
   - There is no UI affordance for either; the viewer drives sync automatically.

### 5) Trash/Restore

- A trash leaves the pad as it is: the file keeps its row, active, and its pad, until the file is deleted for good (see "Files gone for good"). Nothing is written into the file. A public pad stays reachable by its address. A file in the trash is not synced, so its snapshot is the one from before the trash; while the pad lives, the pad holds the current content, and a restore brings it back. What each way of deleting a file does to its pad: [deleting-pads.md](deleting-pads.md).
- A delete - to the trash, or past it - takes the sessions of the protected pads it takes along, in its request and then by background jobs (`RevokeSessionsOnDeleteListener`, `PadSessionRevoker`, `GroupSessionRevoker`, `RevokeFolderSessionsJob`, `RevokeGoneFilesSessionsJob`). Which groups, the rule a group goes by, the budgets and the passes: [sessions.md](sessions.md), "Revoking". The queries' limits bound what they return, not what the database reads (see "Cost at scale"). Nothing here stops the delete, and a restore gives nothing back: the next open makes a new session.
- A restore is heard of after the file is back, so a failure of the pad's step is logged and goes no further: the file is restored all the same, with its versions and without its trash entry, and its next open offers what the restore did not do.
- A file restored into a folder shared from another Nextcloud leaves the pad's step out (`on_federated_share`): that Nextcloud keeps its pads.
- A restore done as a user the app is not enabled for - an admin has limited it to groups - leaves the pad's step out (`AppAccess`): the step can make a pad, so the file comes back without a new one. That includes `occ trashbin:restore`, which acts as the user whose trash it restores. A file with a row keeps the pad the trash left it, and a pad Etherpad lost is not replaced. A check that fails is logged as the step's failure.
- Restore of a file whose row stayed active - every file whose pad the trash kept: the pad is taken back as it is, unless Etherpad has lost it while the file was away (`ManagedPadLifecycle::howLost()`, see "Open (authenticated)"). Then a new pad is made from the file at once (`RestoreService::restoreActiveRow()`, the replacement below), where an open would only offer it: coming back from the trash, the file is surely the one the pad was. Etherpad not answering, or a file that cannot be read, leave the row to the next open, which offers the new pad should the pad be lost. A folder restored does not ask for each of its files: those an open finds lost offer a new pad.
- Restore without a binding row: a new pad from the file's snapshot, whatever `delete_pad_with_file` says: the trash of an earlier version took the pad along, and nothing is left to keep. Unless another file's row names the pad the file names, and that file is still there: then the file is a copy that was never opened, its pad lives on with the original, and the restore leaves it (`copy_of_another_file`). An original whose file is gone - deleted for good, its pad about to go, or vanished - leaves the copy the content, and the copy gets a pad of its own; its open offers the original or a new pad, as any copy's does. That includes the copy a share recipient's delete leaves in the recipient's trash, while the file itself goes to its owner's: restored, it is such a copy, and the pad stays with the owner's file. A file that cannot be read - a legacy Ownpad link without metadata, or one locked now - is left to its open, quietly (`file_unreadable`), as for an active row: the open migrates it, offers its recovery or says what is wrong.
- Restore of a file whose row is `pending_delete`: seen deleted for good, yet back, so the deletion did not happen. The row is active again, and the restore goes on as for any active row. An open of such a file does the same (`BindingService::assertConsistentMapping()`). After a restore that left the step out, the row stays `pending_delete` until such an open, or until the sweep finds the file still there (`clearStaleGone()`, see "Files gone for good").
- The replacement: a new pad from the file's snapshot, the row moved onto it, the file naming it and recording its revision count. A pad behind the file - one without a single revision, with other text than the file saved - is left in place; whoever wrote into it has only that copy. Of a pad that does not exist, what is left - an empty group - goes, and only while it holds nothing: the pad may be back by then, made anew through the API, and a group that cannot be read stays.
  - Of two restores that race for one file only one writes it, and a restore that fails tries to take back what it made (`RestoreService::restoreOntoNewPad`).
  - A restore holds the file's sync lock (`PadSyncLock`) from seeding the new pad to writing the file, so a sync or another restore of the file waits for it. A restore that waits in vain makes no pad: a recovery answers `503`, a restore from the trash logs it as its failure.
  - A replacement that fails - Etherpad gone while the new pad is seeded, the file locked for the write - leaves the active row on the lost pad: moved back onto it when the row was already claimed; should that move fail, the rollback may take the row with the new pad. The next open offers the new pad again.
  - Seeding a new pad takes a while. Through WebDAV the file stays locked meanwhile, and a delete is refused (423, measured against NC 34.0.3); without that lock the file can be deleted again, or written. So the row is claimed only while the file is still where it was and still holds what the restore read of it, read again right before: moved, and the new pad is let go (`file_moved`); written since - an upload, or a sync of a pad made anew that someone wrote into, before the restore took the sync lock - and it is let go too (`file_changed`), since written over, what was written would be gone. Nothing is claimed or written either way, and the next open asks again. A sync that waited for the lock reads the new pad after it: what was written into the pad made anew stays there, its id in the restore's `info` line.
  - The sync lock does not make claim and write one step. A row naming a pad the file does not is left by a request killed hard between the two, by a database that fails again in the middle of the rollback, and, with `filelocking.enabled` false, by a sync of a pad Etherpad made anew, written into after the recovery asked about it, that writes in the moment between its last look at the row and its write, just as the recovery moves the row (see "Sync"; a sync of a pad that is gone fails before it writes, and one of a pad made anew that nobody wrote into writes nothing). Opening the file is then refused as a mismatch. Neither the open nor the recovery settles that; nothing does yet.
  - A write that throws after the content landed - a hook after it failing - keeps the new pad: the file is asked which pad it names, and if it is the new one, row and file agree, and taking either back would leave them naming two pads. Logged at `warning`.
  - A write that throws on a file that then cannot be read either leaves open which pad the file names. No row may be left to contradict it: the row goes, and the file's next open finds no row and offers a pad from its content, whichever pad it names. The new pad stays, named in the `warning`: a write is not atomic on every storage, and one that broke off may have cut the file short, leaving the new pad the last whole copy of what the file held.
  - A row whose access mode is none the app knows gets no new pad, and stays as it is.
- A restore's pad step leaves these lines:
  - `Could not restore the pad of a file back from the trash. The file itself is restored.` at `error`, once for each way in that fails, `via` naming it (`hook` or `event`). A core restore passes twice (see Event Integration), so a line from the hook can be followed by an event pass that did what the hook pass could not.
  - `Legacy trashbin restore hook could not start.`, or `Legacy trashbin restore hook failed.` for anything the listener let through, at `error`.
  - `RestoreFromTrash listener skipped a restored node.` at `warning`, with its reason, when the restored node cannot be resolved.
  - A restore that leaves the pad alone on purpose says so at `debug` only, as `Lifecycle step skipped.` with its reason: a row whose access mode is unknown, a row another flow holds, an active row whose pad is there.
- Upgrading from 1.1.0-beta.1, whose trash deleted pads (`Version000005Date20260928120000`): a trash that could not reach Etherpad left its row `pending_delete`. One whose file is still in a trash, or back in Files, becomes an active row: its pad was kept, and the trash keeps it now. One whose file is gone for good stays `pending_delete` for the sweep. The setting `delete_on_trash` becomes `delete_pad_with_file`, with the value the admin gave it - and until then the old one's word stands, should this code run before its migration; read and written through `IAppConfig` alone, so the value keeps one type. Its three retry jobs (`Hot`, `Warm`, `ColdPendingDeleteRetryJob`) are taken off the job list, rather than left to the first cron run, which drops a job whose class is gone with a warning each, and the `test_fault` key its debug instances could set goes. The index on a row's state (`ep_bind_state_idx`) gives way to one on its state and access mode (`ep_bind_state_mode_idx`), which serves every question by state alone too, from its first column.
- External pads skip lifecycle side effects entirely. Trash/restore only affects the Nextcloud file; the remote Etherpad server is never mutated.

### 5b) Files gone for good

- A pad goes once its `.pad` file is deleted for good and gone from the file cache: from a trash, past it, or with the account that owned it. What each way of deleting a file does to its pad: [deleting-pads.md](deleting-pads.md).
- `GoneFilesListener` marks the rows of files seen deleted for good: `pending_delete`, dated by `deleted_at`. The file cache says what goes: Nextcloud reports every entry it removes (`CacheEntryRemovedEvent`), each descendant of a removed folder too, on 31 to 34. Not every removal is a deletion - a scan drops what vanished outside Nextcloud - so these count:
  - A removal from a trash: a user's (`files_trashbin/files/` on a home storage), a team folder's on the root storage (`__groupfolders/trash/`), or one on the folder's own storage (`trash/`, told from a folder of that name elsewhere by the storage's id). A folder of one of those names on any other storage - an external one, say - is a folder like another. That is the trash emptied, an item deleted there or expired, `occ trashbin:cleanup`, groupfolders' trash alike.
  - A removal of a node Nextcloud deletes, or of anything under it, between the node's `BeforeNodeDeletedEvent` and its `NodeDeletedEvent`: a delete past the trash (a WebDAV `DELETE` with `X-NC-Skip-Trashbin`, the trash app off for the user) takes the node and all under it. Where the node is - its storage and path in the file cache - is looked up as the delete starts, one query by its id. A delete that fails, a locked file say, raises no `NodeDeletedEvent`, and its window stays open for the rest of the process, a cron run's too; it covers the node's own entries only, never what a scan drops elsewhere. A delete that goes to a trash is a move. One within a storage removes nothing from the file cache, and one to another storage that keeps the id is reported as a removal and an insert (`CacheEntryInsertedEvent`), which makes the row active again. One to a storage whose cache is wrapped - an external storage with an encoding option, say - copies the file into the trash under new ids first and then removes the old ones: so an insert into a trash while a node is being deleted closes the delete's window, and what it removes then is not deleted for good. Not `MoveToTrashEvent`: the trash app sends it before it tries, and a delete it then does not take - an app vetoing it, the move failing - goes past the trash, puts nothing there, and counts. Likewise a restore from a user's trash (`BeforeNodeRestoredEvent` to `NodeRestoredEvent`, the window closed by the source's path, as the source has no id once restored): what it removes from the trash is not deleted for good.
  - A user deleted: every file on their home storage, which Nextcloud clears, file cache and all, without a single event. The files are looked up before (`BeforeUserDeletedEvent`), from the home mount (`IMountProviderCollection::getHomeMountForUser()`, as Nextcloud's own cleanup of a deleted user finds it, with no row in the mount cache needed), and marked once the user is gone (`UserDeletedEvent`). A deletion the user backend refuses raises no `UserDeletedEvent` and leaves the files unmarked.
  - What counts is the file's id, never its name: a `.pad` renamed keeps its row, and its pad goes with it.
  - What a scan drops never counts, in a trash or under a delete: `occ files:scan` says so (`NodeRemovedFromCache`) right before the entries go, and the listener leaves that entry and all under it, until the entry's own removal, which Nextcloud reports after all under it: a removal there later in the process counts again. The background scan and the watcher that checks for changes on access send no such word; what they drop in a trash, or under a delete whose window a failure left open, still counts.
  - Versions on a home storage (`files_versions/`) and app data on the root storage (`appdata_*`, previews among them) never count; a file of such a name elsewhere does. Every other removal of the instance comes by the listener too, so each costs a look at its path; one that counts takes a place in a set, written in blocks of 500 (`UPDATE ... WHERE file_id IN`) when full, when a delete through a node is done (`NodeDeletedEvent`, and `\OCP\Files::postDelete`, which a trash's deletes send too), and at the end of the process. A team folder's trash deletes at the storage, so what it removes waits for a full block or the end of the process; a process killed before - a long-running `occ background-job:worker`, say - loses it, and those pads stay, listed as vanished. Only files the file cache has nothing of by then are marked (`BindingService::markIfGone()`), so a removal reported under an id that is not the file's never marks a file that is still there. The rows are looked up first, so a removal of a file without one costs no look into the file cache, and the listener keeps only the files whose rows it marked: a cleanup over millions of entries holds a handful. The request does not touch Etherpad.
  - Nextcloud 34 before 34.0.7, and 35.0.0, report a removed folder's descendants under the wrong ids - their places in a block of a thousand - and again with each block. An object storage as primary storage removes a folder's files one at a time (`ObjectStoreStorage::rmObjects()`), each under its own id. That includes a whole trash emptied, which Nextcloud deletes as one folder (`files_trashbin`), and `occ trashbin:cleanup`. Fixed by Nextcloud server pull request 63998, in 34.0.7 as its backport 64497 and in 35.0.1 as its backport 64498. A Nextcloud that misnumbers sends the block first (`CacheEntriesRemovedEvent`, from 34 on); a block holding id 0, which no file has, is such a block, and none of its removals counts, so no other file's row is marked. The listener hears the block ahead of other apps' (priority 100), so one throwing first - which Nextcloud catches before it sends the removals one by one - cannot keep it away; should the block not come, the removals under wrong ids still mark no file the file cache has, but they can mark the row of a file that vanished before. The files in a folder deleted for good there, or in a trash emptied as a whole, keep their pads and are listed as vanished. 31 to 33 report the right ids, one event each.
  - The listener never stops a delete and never throws: a mark that fails is a warning, and the row counts as vanished (below). One instance hears all of a request's events, as Nextcloud's container keeps the one it made.
- A row is due five minutes after it was marked (`BindingService::GONE_GRACE_SECONDS`): a margin before a step that cannot be undone, for an order of events no one has seen yet. A row is only marked once the file is gone from the file cache, a move keeps the file's entry, and Nextcloud never gives a removed id to a file again, so nothing known needs it.
- `GoneFileSweep` runs on every tick of a five-minute cron (`GoneFileSweepJob`, declared in `appinfo/info.xml`: an add at boot, as before, ran on every request and reset the job's last run; its interval is four minutes, as Nextcloud runs a job only once more than its interval has passed, and five would run it on every other tick), within 20 s (`RunBudget`): rows in `pending_delete` that are due and whose file the file cache has nothing of, the longest untouched first, in batches of 200, ten at most a run. A file deleted past the trash takes its pad within two runs of the job.
  - First, it makes the rows of files the file cache still has an hour after they were marked, active again, 200 a run, with one `info` line: a deletion that did not happen after all - one rolled back, an account whose files were left. Kept waiting, such a row would take the pad of a file a scan drops later, which the app leaves. This runs with `delete_pad_with_file` off too.
  - Right before a pad goes, the file cache is asked once more, and the row goes only while it still waits and names the pad. A pad Etherpad no longer has counts as deleted, and its row goes. A pad Etherpad refuses to delete keeps its row, with a warning the first time, and is tried again an hour later (`updated_at`): it neither holds the head of the queue nor warns every run. Etherpad not answering ends the run with one `info` line, and a key it rejected with the line that names the key ("Errors of the API"). Not answered at a pad an hour or more past its due, the run's line is a warning, with how long the pad has waited, at most once an hour - a settle and a cron run at once may both warn, and with an app config that fails every such run does: nobody may be opening a pad, so no answer of this app says Etherpad is down while the pads wait. When the sweep last warned is kept in the app config (`sweep_warned_at`, lazy), which cron shares with the web whatever the cache, read only at such a pad and written only with a warning. The hour is the pad's wait, not the outage's: a pad that waited for other reasons - deleting off, cron stopped, a refusal the job met an hour before - warns at Etherpad's first lapse. An error that reads as Etherpad not answering - an HTTP error, an answer Etherpad could not have meant - may be the pad's alone, so Etherpad is asked the question it always can (`checkToken`) first: answered, the pad waits its hour like a refused one, and the run goes on; with no time left in the run to ask, it counts as not answered.
  - A row under an id `PadId::isValid()` refuses, which an earlier version's Ownpad migration could bind, goes without its pad and without a call to Etherpad, within the run's budget like any row: Etherpad's API may rewrite such an id onto another pad and delete that one. Its warning names the file but not the pad, as the id may lead to another file's pad. A pad under such an id stays in Etherpad, even one the delete would have taken: one with a `:` on an Etherpad before 3.3.3, or a group pad alone in its group, whose group stays too. A row under capitals, which Etherpad's `lowerCasePadIds` would lower onto another pad, is not caught here ([legacy-ownpad-migration.md](legacy-ownpad-migration.md)).
  - A public pad whose id `PadId::isAppPublicId()` does not take for the app's came in by a shortcut `.pad` file, Ownpad's or written by anyone else, and may be another installation's on the same Etherpad: it too loses only its row, with an `info` line naming the file. A pad's name is what tells them apart, as no version kept where a pad came from; the names are the same since 1.0.0. A row an earlier version imported under an app-shaped name, another Nextcloud's pad, reads as the app's own, and its pad goes; new imports of one are refused.
  - A file marked but still in the file cache keeps its pad.
  - The admin page's settle (`POST /api/v1/admin/settle-pending`) runs the sweep too, within its budget, and takes the rows still in their five minutes and those Etherpad refused within the hour: what the job would do within minutes, or an hour, now - after the admin fixed Etherpad, say. A run tries each row once.
  - With `delete_pad_with_file` off no pad goes here, and the admin page's settle says so, but the rows keep waiting, so switching it on finds them.
- A file gone without being seen deleted is left alone, pad and row with it: one removed outside Nextcloud and dropped by a scan, a team folder deleted as a whole or a storage removed (Nextcloud clears their file cache without an event), a file cache rebuilt. The consistency check counts and lists such rows (`vanished_file_count`), and the admin can delete their pads from there (see "Admin Integrity Check"). A `.pad` file replaced by moving another file onto it through WebDAV goes to the trash first (measured against NC 34.0.3), so its pad goes once it leaves the trash.

### 6) Admin Integrity Check (optional)

1. Admin runs `POST /api/v1/admin/consistency-check`, from the admin page or the API; nothing runs it on its own.
2. It counts the vanished rows (`vanished_file_count`): their file gone from the file cache, still active, never seen deleted for good. Those are the files gone without a deletion the app heard of - from a trash, past it, or with an account; their pads stay (see "Files gone for good"), and they are what the check reports as issues. A row seen deleted for good is on its way and not counted: `pending_delete`, which the sweep takes within minutes, or keeps while `delete_pad_with_file` is off (`pending_delete_count` in the health check).
3. It returns up to 25 of them (`samples`), and how many pads wait to go (`pending_delete_count`). The admin page lists them by pad id and access mode, with how many there are.
4. Its cost grows with the rows, or with the file cache, whichever the database reads: measured at 0.14 to 0.35 s for 500,000 rows and 2 million files (Postgres 16, warm).
5. The admin can delete their pads, from the admin page after a confirmation: one listed file's (`POST /api/v1/admin/delete-vanished`, `ConsistencyCheckService::markVanishedFile()`), or all of them (`POST /api/v1/admin/delete-all-vanished`, `markVanished()`) - as many as the count the admin confirmed, and none if the list no longer has that count. Their rows are marked as files deleted for good (`BindingService::markGone()`, which counts what its update changed), and the sweep takes their pads as any other, asking the file cache once more first; an `info` line says it was the admin's word. For all of them the ids are collected once, up to 500,000 a call - the query reads the whole file cache whatever its limit - and that one query also says whether they are as many as confirmed: counted by another, the list could grow in between, and the limit would take a file the admin was not shown. That holds up to those 500,000: a longer list is counted by a query of its own, as near as that gets. They are marked 500 at a time within a sweep's budget, and what was marked is logged whatever ends the run, a failing chunk too: the queries measured at 0.27 s for the ids and 3.7 s for the marks of 500,000 rows among 2 million files (Postgres 16, warm). Each answer carries the list as it is after the action, at the cost of the check itself. With `delete_pad_with_file` off nothing is marked. A mark cannot be taken back from the page. Deleting such a pad in Etherpad alone leaves its row on the list.
6. Or the admin forgets one listed public pad (`POST /api/v1/admin/forget-vanished`, `ConsistencyCheckService::forgetVanished()`): its row goes, the pad stays in Etherpad, named in an `info` line. The file cache is asked before the row goes, and not again: an id it no longer has does not come back, since a move or a restore updates the file's entry in place, and a question after the delete could only fail with the row gone and nothing logged. Why only a public pad, why the app does neither on its own, and what a forgotten pad is left as: `docs/deleting-pads.md`.

## Cost at scale

What a request, an open viewer and a background run cost the server and
Etherpad, read from the code; a figure that was measured says so. Nextcloud's own work - mounts, the file cache, file versions - is
not counted. "Etherpad call" is one request to its API, with a 15 s
timeout unless named. The app has one table, `ep_pad_bindings`, one row
per `.pad` file, read by its unique index on `file_id`.

### Per request

| Request | App table | `.pad` file | Etherpad calls |
|---|---|---|---|
| Open, writer of a protected pad | 1 row | 1 read | 3-4: `getRevisionsCount` (3 s), `createAuthorIfNotExistsFor`, `createSession`, and `listSessionsOfAuthor` when the browser carries session ids |
| Open, writer of a public pad | 1 row | 1 read | 0-2: `getRevisionsCount`, and `getText` at revision 0 (3 s each) |
| Open, reader | 1 row | 1 read | 0 for a protected pad, `getReadOnlyID` for a public one |
| Public link, writable, protected pad | 1 row | 1 read | 2 for a returning visitor (`getRevisionsCount`, `getSessionInfo`), 3 for a new one (`createAuthorIfNotExistsFor`, `createSession`) |
| Read-only content | 1 row | 1 read | 1 `getHTML`, at most 5 MiB; a pad on another server: a DNS lookup and its export, at most 5 MiB and 20 s |
| Timed sync that cannot claim the file | none | none | none; one memory cache read, and an add and a second read where a claim comes in between |
| Sync, nothing changed | 1 row | 1 read | 1 `getRevisionsCount`; a memory cache read and add for a timed sync, a write for any other |
| Sync, pad changed, or forced | 1 row, 1 per write attempt | 1 read, 1 write | 3: `getRevisionsCount`, `getText`, `getHTML`, neither of the last two capped; a memory cache read and add for a timed sync, a write for any other |
| Embed page | none | none | none; the open it starts costs as above |

- A protected open makes a new Etherpad session every time, by design:
  Etherpad checks a session's `validUntil` on every socket message, so a
  reused one could expire mid-edit. Sessions live six hours and are
  collected afterwards (below). The open also asks the job list up to five
  times whether the author's collector is queued.
- The `.pad` file is read whole, stored HTML included, and its size is
  not capped. A file lock retries the read or the write up to four times,
  about a second in all; each sync, and each restore onto a new pad,
  waits up to 3 s for another sync or restore of the same file
  (`PadSyncLock`, held across the Etherpad calls), and a core trash
  restore may wait twice, in its hook pass and its event pass.
- Only the public routes are rate-limited: an open 300 times a minute,
  the content 60, per address signed out and per user signed in. Behind a
  proxy missing from `trusted_proxies`, all anonymous visitors share one
  address.
- Without a memory cache, every public open makes an Etherpad session and
  all visitors of a link share one author (`PublicLinkSessions`,
  `PublicLinkVisitors`); with a local cache alone, each web server keeps
  its own.

### Open viewers

A writer's viewer or embed page sends a sync every `sync_interval_seconds`
(default 120, from 5 to 3600) while its tab is visible, and one forced
sync when the tab is hidden or left; nothing polls the sync status. N
visible viewers therefore cost N/120 requests a second - 8 for 1,000
viewers, 83 for 10,000 - at the 5 s floor N/5. Each looks at its file
with a row read, a file read and one Etherpad call, except where it
cannot claim the file: with a memory cache, the viewers of one pad cost
at most about two such looks an interval together, and no more than
there are viewers.

Every viewer of a pad syncs on its own timer. While someone types, each of
them would find a new revision and write, a file version each time: a
timed sync (`periodic=1`) runs only where it claims the file for half the
interval (`RecentSyncs`), so it is looked at, and written, at most about
twice an interval however many have it open, and the others ask
Etherpad nothing. While a viewer shows it, at most about an interval and
a half passes between two looks, save where one user's timed syncs keep
failing (below). That takes a memory cache; without one, V viewers of one
pad write it up to V times an interval, and where each web server keeps
its own, only the syncs one server takes are paced. A claim stands for a
try: where the timed syncs of one user keep failing for that user alone
- a lock someone else holds through files_lock, a key that cannot be
read - that user holds off every other user whose timer comes within
half an interval after theirs, round after round, and the file's
snapshot, and backups of it, stay behind until another user's sync that
is not timed: a forced one, which a browser closed hard does not send, or
a call of the API. A sync that is not timed is never deferred; a forced
one - a viewer leaving, an embedding host asking - fetches the pad's text
and HTML even when its revision has not moved.

Measured with `tests/load/` on the container stack - Nextcloud 34 with
Redis for locks and the distributed cache, Postgres 16, on ten cores of a
laptop that also ran the load, each viewer keeping its cookies - so the
times stand for that machine, the ratios for any:

- Five viewers to a pad, someone typing into some of the pads: paced, a
  sync made 0.32 Etherpad calls, and a typed pad was written about once
  an interval. Sent without `periodic=1`, a sync made 1.26 calls, and a
  typed pad was written three times an interval, most writes leaving a
  file version.
- A deferred sync took about two thirds as long as a look and a quarter
  as long as a write, so what sets the load is the number of requests -
  visible viewers divided by the interval - whether or not anyone types.
- That stack took 100 syncs a second with a 95th percentile near 0.1 s,
  and fell behind at 150. At the default interval, 100 a second would be
  12,000 visible viewers. Without Redis, and with Postgres at its default
  of 100 connections, below Apache's 256 workers, syncs answered 500 once
  the connections ran out.

### Deleting, the trash, restoring

- Every delete, by any user, of any file: one file cache read by primary
  key, and for a file one row read. For a folder, one look at the table
  says whether any protected pad is active on the instance; if one is, the
  folder is walked level by level for the protected pads in it, at most
  10,000 folders and 100 pads, two queries per 500 folders a level
  (`ProtectedPadsOfNode`). The query for the folders reads the children
  of the folders walked, files too, until it has its limit of folders, as
  the `parent` index does not narrow them by type; the one for the pads,
  a join with the binding table, read all of them in every plan measured,
  at 2,000 active protected pads also reading each of those. So what they
  read grows with every entry in the folders walked. Measured once each
  on Postgres 16 with generated data, statistics taken on it (2.2 million
  file cache rows in 1,000 storages of about 2,000 rows and one of
  200,000; 2,000 and 100,000 active protected pads): both queries under a
  millisecond for a folder of 200 files; the pads' query 0.6 and 0.8 ms
  for a level of 10 folders with 2,000 files; both about 40 and 95 ms for
  a level of 100 folders with 200,000 files. Asking first whether the
  folder's storage holds an active protected pad took about as long as
  such a walk in a small storage, under a millisecond. In the large one,
  which held none, it took 13 and 215 ms on every folder deleted there,
  small ones too, reading the rows of the pads' files in other storages -
  at 100,000 pads nearly the whole file cache - partly from outside
  Postgres's buffer cache. It would pay off only for a large folder in a
  storage that holds none, and at 100,000 pads not even there.
- A protected pad deleted or put in the trash loses its sessions in the
  request: `listSessionsOfGroup` and up to 100 deletions within 2 s. The
  rest goes to a job per group, up to 100 groups a delete; past those, a
  job finds the other groups by the rows
  (`BindingService::activeProtectedPadsAfter()`), 500 a page by file id,
  then their places in one query, and queues 250 groups a minute at most.
  So what it costs grows with the instance's protected pads, not the
  folder's entries. The page, measured
  on Postgres 16 with generated data, statistics taken on it: under 0.5 ms
  with 100,000 protected rows, alone or among 500,000, and under 3 ms with
  2,000 among 400,000, where it reads all of them through the index on
  state and access mode, and sorts. Not measured on MySQL or SQLite.
- A protected pad's file deleted for good costs a batch's job and, for its
  group, the job above: a full pass, about two calls to Etherpad, and a
  second look that ends at once where the sweep has taken the group by then.
  A file deleted past the trash has that group queued by its request too,
  and the batch leaves that pass where it is, for one more query.
  On a five-minute cron, a trash of a thousand protected pads emptied is up
  to about three thousand calls over about twenty minutes, and about four
  thousand with deleting off or where Etherpad refuses a delete, as the second
  look then asks both questions again; the sweep's calls come on top. Most of
  their sessions went when they moved to the trash: which ones did only
  Etherpad can say, for the same call.
- File cache removals cost an in-memory check each; those in a trash or a
  delete are collected and looked up 500 ids at a time, one indexed query.
- Measured on the stack above with two million file cache rows, the
  queries of a delete, the sweep, a folder's walk and an account's
  deletion all went through an index, each under a millisecond. A folder
  of 100 opened protected pads went to the trash in about half a second,
  a request that made 200 calls to Etherpad for their sessions.
- A pad whose file is deleted for good goes with the sweep, within about
  ten minutes: one or two Etherpad calls per pad (`deletePad`, or
  `listPads` and `deleteGroup`).
- A `.pad` file restored on its own costs a file cache read, a row read,
  a file read and the lost-pad question (1-2 calls, 3 s each). A pad
  Etherpad lost is made anew in the restore's request: about nine calls,
  without a budget over them all. A restored folder is not looked into:
  its restore asks Etherpad nothing, and each of its pads is looked at
  when it is next opened.
- An account's deletion joins the table with the file cache on the
  account's home storage and marks what it finds, 500 rows at a time.

### Background jobs

| Job | Runs | A run takes at most | With nothing to do |
|---|---|---|---|
| `GoneFileSweepJob` | every 4 min, on a 5-minute cron tick | 10 batches of 200 rows, 20 s of Etherpad calls | two queries on the table |
| `CollectExpiredSessionsJob` | one per author with sessions, at their expiry plus 5 min, or a minute later while a backlog lasts | one listing of at most 4 MiB and 15 s, 250 deletions, 20 s | does not run: it is queued by an open |
| `CollectExpiredGroupSessionsJob` | one per group opened through a link, at most hourly while sessions live | as above | as above |
| `RevokeGoneFilesSessionsJob` | one per 100 groups of a block of files seen deleted for good, so one per group where a trash goes file by file; a process hands over 100 groups per 30 s, due that much later; back after a minute with what is left | each group's queueing, 20 s | does not run |
| `RevokeFolderSessionsJob` | one per folder deleted past what its walk reached, at once, a minute later while rows are left | pages of 500 rows, one query for their places, 250 groups queued, 20 s | does not run |
| `RevokeGroupSessionsJob` | one per protected group deleted, at +60 s and +600 s | one listing, 250 deletions, 20 s; a file cache query before each deletion | as above |
| `RevokeAuthorSessionsJob` | one per logout, account deleted or disabled whose request left live sessions issued by its cutoff, had no time to list them or could not list them, at once; one more per account deleted or disabled with an Etherpad author, a minute later; again a minute after a pass that deleted some | one listing of at most 16 MiB and 15 s, 250 deletions, 20 s | as above |

A listing past 4 MiB, or one that keeps timing out while Etherpad answers
otherwise, parks the collector for a day. `RevokeGroupSessionsJob` reads its
listing whole; one past 16 MiB ends `RevokeAuthorSessionsJob`. In an Etherpad
outage, every logout, deleted or disabled account that has opened a protected
pad queues an account's job, a delete or a disable a second one a minute out.
Revokes in different seconds do not share a row, as their cutoffs differ, and
each row lists four times, up to 15 s each, before it gives up.

On the stack above, one run of the sweep took 1,000 rows of files deleted
past the trash in about five seconds, with `listPads` and `deleteGroup`
for each pad.

### Admin actions

- The consistency check counts the rows whose file the file cache lost
  and reads 25 of them, in one request, with two joins that read the
  whole file cache: on the stack above, about 0.1 s each at two million
  rows. They grow with the file cache far more than with the pads.
- Checking pending pads runs the sweep at once, as above.

### What every user pays

- Every Files and Viewer page of a user the app is enabled for, and every
  public share page, loads about 52 KB of JavaScript and 5 KB of CSS,
  which register the Viewer handler and send no request. An account the
  app is not enabled for pays this only on a public share page. Every page
  allows the Etherpad host as a frame source.
- Every delete and restore makes the queries above.
- An install, an app update and `occ maintenance:repair` read the whole
  file cache until a repair has once finished in a run that found
  `config/mimetypemapping.json` mapping `.pad` to the app's MIME type
  (`pad_files_mime_version` in the app config, raised when the repair
  changes), and again wherever the mapping was missing - another app's, a
  config directory that lost it. So an install that writes the mapping
  scans twice: when the app is enabled, and on the next update or repair,
  as processes started before the mapping was written may have added
  files untyped during the first. Enabling an app installed already runs
  the step twice in a row, after the migrations and as the install step:
  where the mapping was missing, it scans twice at once, and the second
  records. The repair is one statement without an index: the MIME type
  and its part on every name ending in `.pad` that lacks either
  (`LIKE '%.pad'`), and the part on every file of the pad type under
  another name. Otherwise they read none: with the mapping in place,
  Nextcloud types each `.pad` file it adds. How to run it again, and what
  several web servers need, is in the README's Troubleshooting.

### What grows without a bound

- Etherpad authors: one per user, per public link and per visitor of a
  writable link (up to 250 a link an hour). Etherpad cannot delete an
  author.
- Two user preferences per user who opened a protected pad (author id and
  name), until the account is deleted.
- With `delete_pad_with_file` off, the rows of files deleted for good stay,
  and every sweep run reads them.
- A file whose pad Etherpad refuses to delete keeps its row, tried again
  every hour.

## Main Frontend Modules

- `src/viewer-init.js`
  - Registers the MIME handler synchronously through `@nextcloud/viewer`.
  - Supplies `src/viewer-main.js` as the handler's component.
- `src/public-share-main.js`
  - Opens the root file on public single-file `.pad` shares with the native Viewer context.
  - Hands existing public folder-share links with `path` and `files` to that Viewer once; normal folder navigation remains native.
- `src/viewer-main.js`
  - Open URL resolution via CSRF-protected `POST` endpoints:
    - `open-by-id` (preferred)
    - `open` (fallback)
  - Handles initialize-retry when frontmatter is missing.
  - Triggers periodic/unload-safe sync loop for authenticated native viewer sessions.
- `src/embed-main.js`
  - Powers the minimal `/embed/by-id/{fileId}` page for trusted host integrations.
  - Same-origin open flow via `open-by-id` and optional `initialize-by-id` retry.
  - Implements trusted host message contract and close-flush ack protocol.
- `src/embed-create-main.js`
  - Powers the minimal `/embed/create-by-parent/{parentFolderId}` launcher page.
  - Same-origin create flow via `POST /api/v1/pads/create-by-parent`.
  - Redirects to returned `embed_url` after successful creation.
- `src/lib/*`
  - Shared constants, URL builders/parsers, Nextcloud runtime helpers, OC compatibility helpers, DOM helpers, and API client code.

## Errors of the API

- `PadControllerErrorMapper` (signed in) and `PublicViewerControllerErrorMapper` (public shares) answer an error with a sentence of their own, translated unless it refuses a request the app's own pages never send (`docs/i18n.md`); `code` and `retryable` come from `ApiErrorCode`, and `docs/api-reference.md` lists the codes. An exception's message is for the log; only a refusal reaches the reader as it was thrown: a refused name translated, a refused parameter in English. Why a pad on another server cannot be linked or read travels as a reason code (`ExternalPadException::reason()`, set where it is thrown), which `PadControllerErrorMapper` puts into a translated sentence; a public share's reader gets one sentence for all of them.
- The viewer and the embed page offer "Try again" where the same open may work later (`isRetryableOpenError()` in `src/lib/pad-open-flow.js`); the button runs the whole open again. That is every answer with `retryable` (`docs/api-reference.md` lists the cases); `pad_file_changed`, which an open meets only while initialising the file, with what the server made taken back or kept for the file's next open; any step of the open that got no answer, the initialise too; and a `429`, Nextcloud refusing one request too many, from a route's throttle or its protection against guessing, which says so in a translated sentence and does not try again by itself. The second try opens first and finds a pad the first try set up, and one still being set up is safe to meet: the server compares the file before it writes, a file has one binding row, and a pad that lost either race is rolled back. No "Try again", no "Refresh" for the content and no second recovery after a `401` or `412` (`needsNewPage()` in `src/lib/fetch-helpers.js`), also when the body broke off after the status: Nextcloud refuses an ended session, an outdated request token or an app no longer enabled for the user, in English, and this app a request from no one logged in; another try meets the same refusal. The viewer, the embed page, the create page and the admin page say instead, in a translated sentence, what helps; the viewer and the embed page offer "Reload page", the embed page not after a `401`, since Nextcloud's login does not open inside another site's page.
- `fetchJsonWithTimeout()` marks a request that got no answer from this app as `unanswered`: its own timeout, a failed network, also while the body streams in (the status, if one came, goes along), and a 5xx that cannot be this app's answer by what `docs/api-reference.md` says of its errors: one whose body is not JSON, or a 502, 503 or 504 without `retryable`. A proxy, Nextcloud in maintenance or PHP dying midway sent it. It says only that, since whether another try is safe depends on the request. A recovery that got no answer is not offered again: the clients open the file instead, which shows the pad if it went through and the recovery card if not. So too after an answer that says the file is no longer the case the recovery was offered for (`opensAgainAfterRecovery()` in `src/lib/pad-open-flow.js` names them); every other failure keeps its sentence beside the button. Both clients say "no answer" in a translated sentence of their own rather than the browser's English.
- After a click whose button goes away or is disabled with the focus on it, a second try or a recovery, the viewer and the embed page hand the focus to the card's first action, or to its message (`src/lib/hand-focus.js`). Not on the first load, and not from a form field or an editor, where someone may be typing by then. The embed page sits in another page: it does it without scrolling, and only while it still has the focus. The message of each error card is `role="alert"`, so an error is read out when it appears, the first one too.
- This instance's Etherpad not reachable answers `503` with `retryable`, and so does one that rejects this Nextcloud's API key (`EtherpadKeyRejectedException`: Etherpad's own code 4, under HTTP 401 as Etherpad sends it - its API gives a 403 code 4 too - or under a success status; a 401 or 403 without it says nothing of the key - a proxy or firewall in front may send one - and is an HTTP error), as every call fails alike until an admin fixes the key, with a sentence that sends the reader to the admin, on a public share to the share's owner. A request made while no address for Etherpad's API or no key is saved (`EtherpadNotConfiguredException`) answers `503` with `retryable` too. A refusal from this instance's Etherpad (`EtherpadRefusedException`: a pad or group it does not have) answers `400`. A pad on another server (`ExternalPadException`) is neither: `400`, with `retryable` where the same request may work later (`ExternalPadException::mayWorkLater()`). Which is which the exceptions say (`EtherpadClientException::isEtherpadUnreachable()`); the answer and the log both go by it.
- Each error answered is logged once, by `ApiErrorLog`; the services under the mappers leave it to it, save the few lines that explain a refusal nothing else would (a name another create has locked, a file a create will not write over, a refused legacy migration):
  - A rejected key: `Etherpad rejected this Nextcloud's API key: ...`, naming where to check it, an error once a minute for the instance and at debug for the rest of that minute, on a minute apart from an outage's, so neither hides the other. The sweep, the jobs that revoke or collect sessions, the listeners that revoke sessions, and the restore of a file without its row, which makes a new pad, write the same line where they meet the key, wrapped in another error too, so it does not wait for someone to open a pad. Written outside a web request - system cron, occ - the line shares the answers' minute only through Redis or Memcached: APCu there is the process's own, and without `apc.enable_cli` Nextcloud gives the CLI no cache, so each such line is an error. The client takes the key out of what Etherpad says before it is part of a message. Etherpad not reachable: `Etherpad could not be reached while answering a request.`, a warning once a minute for the instance and at debug for the rest of that minute, since an outage reaches every open viewer's sync. No API address or key saved (`EtherpadNotConfiguredException`): `Etherpad is not configured: set its host and API key in the Pads admin settings.`, the same, on a minute of its own. Refusing: `Etherpad refused a request.`, once a minute for each file, since each is a case of its own (a pad deleted in Etherpad, a group gone), and once a minute for all refusals that name none. Without a distributed cache, or with one that throws, each is a warning, the rejected key an error.
  - A `.pad` and its row that do not match (`BindingMismatchException`): `A .pad file and its pad binding could not be matched.`, a warning. A row that could not be written (`BindingNotCreatedException`): `Could not create pad binding.`, an error with the database's cause.
  - The unforeseen: an error under the endpoint's line (`Pad recovery API failed`, `Pad sync failed`, ...), or `Unhandled pad controller error` / `Unhandled public viewer error`.
  - Anything else - what the request got wrong, a pad on another server: `A request was refused.` at debug, with the exception's message, which says more than the answer: for a pad on another server, what that server sent.
  - The line names the request's file (`ApiErrorLog::fileNamedBy()`): signed in by `fileId` and `file`, on a public share by `fileId` only, since a public path may be a DAV URL carrying the share token.

## What a log may carry

Almost everything the app passes around is a credential or a document: an API key, a session cookie, a share token, the address of a pad on another server, a whole pad. Three rules keep them out of the log, each for a case the others do not reach.

- **The app's own log lines carry no exception.** A throwable handed to the logger takes every stack frame's arguments along. `SafeError::context()` is the shape that replaces it: the class, the message, and the frames that led there without their arguments. `LogContextTest` reads the source for a log context that carries a throwable.
- **An exception that leaves the app meets a list.** Nextcloud's own handler serializes it with every frame's arguments, however the app logs. `SensitiveMethods::ALL`, registered in `Application`, names the methods whose arguments Nextcloud replaces.
  - What earns an entry is a method that takes a credential or a document as a string, or a credential as a list: session ids, the secrets to take out of a message, the picker's fields with a pad's address in them. A pad's address counts as a credential, as one of a pad on another server opens it to whoever has it; a pad's id does not: the app logs its own pads' ids, and an external pad's `ext.` id names the remote pad but not its server. The route it is on does not matter, nor whether it can throw: both are properties of today's code.
  - An entry has a price, paid only in such a trace: the frame loses all its arguments, and every other frame loses whatever equals one of them, a file id or `false` as well. That is also its use: a credential a listed frame holds is gone from the frames that only passed it on. Nextcloud's own list does the same to every method whose name contains `create`, `update` or `sync`.
  - `SensitiveMethodsTest` checks that every entry exists, and reads the source for methods that take a document or a credential so and are not on the list. It goes by the parameter's name, so a parameter says what it holds: `$carriedSessionIds`, not `$carriedIds`. A parameter under such a name that holds something else is excused by name, one parameter at a time.
  - Where a credential has no name of its own, the method is listed by hand and no test can tell: the settings form as it was sent, with the API key in it; the uid a public share opens a protected pad under, which is made of its token; the `file` a request names, which may be a public DAV address with the token in its path; the parts an external pad's address is split into for its export. A test fails a create from the external tile and reads the exception as Nextcloud would write it, with only the app's entries.
  - A share token is also in the address of the public routes, and Nextcloud writes a request's address into each of its log lines. The entries keep a trace from being a second place for it; they do not keep it out of the log.
  - From PHP 8.2 on, `#[\SensitiveParameter]` hides a parameter in its own frame, but unlike an entry it leaves the same value in the frames that passed it on. It can take over once the app's floor is a Nextcloud that needs PHP 8.2, on every frame such a value passes through; Nextcloud 32 still runs on 8.1, where the attribute does nothing.
- **The objects a document or a credential travels in keep it private.** Of an object argument Nextcloud writes the class and the public fields. So these hold what they carry in private fields behind methods, and a method that takes one of them needs no entry, the next one included:
  - a document: `ParsedPadFile`, `PadSnapshot`, `LivePadHtml` and `CreatedFileClaim`;
  - a credential: `ApiKey` and the two settings objects that hold one, `PadOpenTarget`, `PublicPadOpenTarget` and `PublicPadContext` with the session cookie, the address that carries a share token and the pad's addresses, and `ParsedPadFile`, `PadMeta` and `PadResolution` with a pad's address.
  - `DocumentStaysOutOfTracesTest` and `CredentialStaysOutOfTracesTest` show each as a trace would, and read the source for a field under one of a document's or a credential's names that anything outside its class can read - declared `public` or public without the word. The names are the ones the parameters are read by (`Tests\Support\NamesOfSecrets`), and the reading is PHP's own tokens (`Tests\Support\AppSource`).
  - A pad's id is not among them: the app treats it as a name, in the `.pad` file, in the admin's list of vanished pads and in log lines on purpose. A pad's address is: for a pad on another server it is all it takes to open it.

For new code: pass a document or a credential as one of those objects where there is one, not as its text. A method that has to take it as a string goes on the list, and a new object that carries it keeps it private and gets a case in the test.

## Event Integration

- `OCA\Files\Event\LoadAdditionalScriptsEvent`
  - Register the viewer handler before Files initializes.
- `OCA\Viewer\Event\LoadViewer`
  - Register the viewer handler on other pages that load Viewer.
- `OCA\Files_Sharing\Event\BeforeTemplateRenderedEvent`
  - Register the viewer handler on public-share pages and load the one-shot opener for public single-file `.pad` shares or existing compatibility links.
- `OCP\Files\Cache\CacheEntryRemovedEvent`, `OCP\Files\Cache\CacheEntryInsertedEvent`, `OCP\Files\Cache\CacheEntriesRemovedEvent` (from 34), `OCP\Files\Events\Node\BeforeNodeDeletedEvent`, `OCP\Files\Events\Node\NodeDeletedEvent`, `OCP\Files\Events\NodeRemovedFromCache`, the event named `\OCP\Files::postDelete`, `OCA\Files_Trashbin\Events\BeforeNodeRestoredEvent`, `OCA\Files_Trashbin\Events\NodeRestoredEvent`, `OCP\User\Events\BeforeUserDeletedEvent`, `OCP\User\Events\UserDeletedEvent`
  - Mark the rows of files deleted for good (see "Files gone for good").
- `OCP\Files\Events\Node\BeforeNodeDeletedEvent`, `OCP\Files\Events\Node\NodeDeletedEvent`
  - Take the sessions of the protected pads a delete takes along (see Trash/Restore).
- `OCP\User\Events\UserLoggedOutEvent`, `OCP\User\Events\BeforeUserDeletedEvent`, `OCP\User\Events\UserChangedEvent`
  - Take the account's own sessions: on a logout, as the account's delete starts, while Nextcloud still has its Etherpad author, and once the account is disabled; what the request leaves, and after a delete or a disable what opens under way issue, by `RevokeAuthorSessionsJob` (see `docs/sessions.md`, "Revoking").
- `OCA\Files_Trashbin\Events\NodeRestoredEvent`
  - Restore lifecycle.
- `\OCA\Files_Trashbin\Trashbin::post_restore` (legacy hook)
  - Restore lifecycle for groupfolders, which fires no `NodeRestoredEvent`. Core fires both, the hook first, to the same listener: the event pass is a second try at what the hook pass could not do - after a hook pass that failed on the database, or could not read the file. What the hook pass decided - the pad restored, made anew, or left as it is - the event pass leaves, rather than ask Etherpad the same again; so it does after a hook pass that asked Etherpad and got no answer, or an error, so that a restore asks an Etherpad that hangs once, not twice. Every hook pass starts afresh.
