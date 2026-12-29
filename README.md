# Etherpad Integration for Nextcloud

This plugin lets you surface pads from an Etherpad instance inside Nextcloud and organize them there like other files.

## Core Features

- Each Etherpad pad is represented by a `.pad` file inside Nextcloud
- `.pad` files live in normal Nextcloud folders and integrate with sharing, trash, restore, and file organization
- Opening a `.pad` file in Nextcloud opens the linked Etherpad pad inside the native Nextcloud file viewer in an iframe
- Protected and public pad modes
- Public folder/file share support for `.pad`
- Periodic sync from Etherpad into `.pad` snapshots
- Pad text is searchable through Nextcloud's full-text search, where that is set up
- A pad lives as long as its file: the trash keeps it, and it goes once the file is deleted for good
- A `.pad` file whose pad is gone gets a new one from its snapshot: at once when it comes back from the trash, and offered when it is opened

## Screenshots

Create a pad straight from the Files app with `+ New`:

![The Nextcloud "+ New" menu showing the New pad entry](docs/screenshots/new-pad-menu.png)

Open a `.pad` file and the linked Etherpad pad loads in the native Nextcloud viewer, with real-time collaboration and per-author colours:

![A pad open inside the Nextcloud file viewer, two authors editing a Team Roadmap in real time](docs/screenshots/embedded-editor.png)

Pads live alongside your other files and behave like any other Nextcloud file:

![A .pad file listed in the Nextcloud Files app](docs/screenshots/pad-in-files.png)

## Requirements

- Nextcloud `32.0.9` to `35` and PHP `8.1` to `8.5` (see [appinfo/info.xml](appinfo/info.xml))
- On Nextcloud 33, `33.0.3` or later: the Viewer of 33.0.0 to 33.0.2 lacks a fix, and a click on a `.pad` file downloads it instead of opening the pad
- On Nextcloud 34 before 34.0.7, and on 35.0.0, unless files are kept in an object storage as primary storage: the pads of a folder deleted for good, or of a trash emptied as a whole, stay in Etherpad. The consistency check on the admin page lists them for deletion, and a public one stays reachable by its link until then ([docs/deleting-pads.md](docs/deleting-pads.md))
- Etherpad reachable from Nextcloud server
- Etherpad API key
- HTTPS for production deployments
- For protected pads in the embedded viewer: Nextcloud and Etherpad must allow iframe embedding and send compatible cookies.
- Recommended: run Nextcloud and Etherpad on the same registrable domain, for example `cloud.example.org` + `pad.example.org`.

## Etherpad Compatibility

- Works with different Etherpad releases via API version detection (fallback supported).
- This plugin requires Etherpad API key mode (`authenticationMethod: "apikey"`).
- OAuth-only Etherpad setups are not supported by this plugin.
- Leave Etherpad's `lowerCasePadIds` off, as it is by default. With it on, Etherpad lowers the capitals of a pad id it has no pad under, so a legacy Ownpad file whose pad id has capitals can reach another file's pad; see [`docs/legacy-ownpad-migration.md`](docs/legacy-ownpad-migration.md).

## Ownpad Compatibility

- Running this app and Ownpad at the same time is not supported.
  - Both apps hook into `.pad` MIME/viewer handling, which leads to ambiguous file-type resolution and open-action conflicts.
- Legacy Ownpad `.pad` files (`[InternetShortcut]` + `URL=...`) are automatically migrated to this app's binding-and-`.pad` model the first time a user opens them. The migration branches on the source URL's origin and the embedded pad-id:
  - Same Etherpad server, free-form pad-id → re-bound as a managed public pad.
  - Same Etherpad server, group pad-id (`g.<group>$<name>`) → re-bound as a managed protected pad.
  - Different Etherpad server → converted to an external (`ext.*`) public pad pointing at the original URL.
- **Importing protected (group) pads is off by default.** A legacy `.pad` names the pad it opens, and for a group pad that name also picks the Etherpad group a session is minted for. Turn **Allow importing protected pads from legacy Ownpad files** on only where this Nextcloud is the only thing creating group pads on its Etherpad server. Public pads are imported either way, and a refused import leaves the `.pad` untouched.
- If two Ownpad `.pad` files point at the same pad, only the first one to be opened gets the binding; the second is treated like a copied pad (no second binding row, the existing copy-of-a-pad flow handles open from there). See [`docs/legacy-ownpad-migration.md`](docs/legacy-ownpad-migration.md) for the full state table, audit-log shape, and the security rationale.

## Install

The repository contains Vite-built frontend assets in `js/`. If you change
files in `src/`, rebuild before copying the app:

```bash
npm install
npm run build
```

### 1) Copy app into Nextcloud

Place this repository as:

`<nextcloud-root>/apps/etherpad_nextcloud`

### 2) Enable app

```bash
php occ app:enable etherpad_nextcloud
```

Enabling the app registers the `.pad` type, its icon and its name with
Nextcloud. One step is not part of that, because only an `occ` command writes
the browser's copy of the icon mapping:

```bash
php occ maintenance:mimetype:update-js
```

If `.pad` files still open or look wrong afterwards, see
[Troubleshooting](#pad-downloads-instead-of-opening-in-viewer).

### 3) Open admin settings

Go to:

`Settings -> Administration -> Pads`

and configure:

- Etherpad base URL
- Etherpad API key (OAuth is not required; Etherpad API key auth is used)
- Etherpad API URL (optional; for a server that reaches Etherpad at another address. Empty, or the base URL again, the API follows the base URL. After an upgrade, check that this field holds no copy of an earlier base URL)
- Etherpad session cookie domain (see below)
- Protected pads, Public pads: which pad types users may create (see below)
- Import of protected pads from legacy Ownpad files: off by default; leave it off unless this Nextcloud alone creates group pads on your Etherpad server (see [docs/legacy-ownpad-migration.md](docs/legacy-ownpad-migration.md))
- .pad file sync interval (seconds)
- Delete the Etherpad pad when its .pad file is deleted permanently
- Allow linking external public pads, and the External Etherpad host allowlist (optional; empty, it trusts every public HTTPS host); both also decide whether a public pad of a file shared from another Nextcloud is read live
- Trusted embed origins (optional)

Two settings control which pad types the app offers, both enabled by default:

- **Protected pads** — only people who can open the `.pad` file in Nextcloud
  can open the pad. Created as Etherpad group pads, which require a session
  issued by Nextcloud.
- **Public pads** — anyone with the pad link can open the pad, without a
  Nextcloud account.

Switching a type off hides its `+ New` entries and refuses new pads of that
type on the API create endpoints. Pads that already exist keep working either
way.

Two paths fall back rather than refuse, so nothing gets stranded: a template
carrying the disabled mode, and the first-open initialisation of a `.pad`
that arrived outside the app (over WebDAV, say). Both create the pad in the
enabled mode; only with both types off is creation refused outright. Note
that this can widen access — a protected template becomes a public pad when
protected pads are off.

The setting decides what the app offers; it is not a hard boundary against a
user who crafts `.pad` files by hand. Recovering an orphaned `.pad` from its
snapshot still re-provisions the mode recorded in that file, because rescuing
existing content takes precedence.

Linking external public pads is governed separately by the external pad
policy and is unaffected by these two settings.

### 4) Check iframe and cookie setup for protected pads

If protected pads should open inside the Nextcloud viewer iframe:

- Etherpad responses must allow embedding from your Nextcloud origin.
- Reverse proxies must not enforce a conflicting `X-Frame-Options` policy.
- A `Content-Security-Policy: frame-ancestors ...` header on the Etherpad side is the most reliable modern setup.
Protected pads additionally require Nextcloud and Etherpad to **share a parent
domain**, unless both run on the same host. Nextcloud issues the Etherpad
session cookie from its own response, and a browser only accepts a `Domain=`
that covers the host which sent it. A response from `cloud.example.org` can
therefore never set a cookie that reaches `pad.otherdomain.example`, and
`SameSite=None` does not change that — it governs whether an already valid
cookie is sent cross-site, not which domain may be set.

- Same host for both: nothing to configure, a host-only cookie covers it. If
  the port is the same too, a malicious script in Etherpad could act as the
  logged-in Nextcloud user, and `Test Etherpad connection` warns about it. A
  hostname of its own for Etherpad, as in the next point, avoids that.
- Shared parent domain: the settings page derives the cookie domain and
  stores it with the first save, after which it no longer follows a change
  of either host. Etherpad's default `SameSite: Lax` usually works.
- Unrelated registrable domains: protected pads cannot work with the current
  session model. If a reverse proxy already serves Etherpad under the Nextcloud
  domain, put that address in the base URL — pad links use it, so the cookie
  follows. Otherwise move one host, or switch protected pads off and offer
  public pads instead.

The check compares the Nextcloud host with the host in the base URL, which is
exactly the address the browser loads a pad from. A proxy alias therefore
counts as soon as it is the configured base URL, and does not need to be
detected separately.

Example:

- `cloud.example.org` + `pad.example.org` -> works, cookie domain `.example.org`
- `cloud.example.org` + `cloud.example.org` -> works, host-only cookie
- `cloud.example.org` + `pad.otherdomain.example` -> not supported for protected pads

`Test Etherpad connection` reports this alongside the connection result, and the
settings page shows it without running the test.

## Upgrade

Check the [requirements](#requirements) first: the app has to support the
Nextcloud version at every step. If your Nextcloud is too old for the new app
version, upgrade Nextcloud first. If you upgrade Nextcloud beyond what the
installed app supports, upgrade the app first, to a version that supports
both.

1. Recommended: back up the Nextcloud database.
2. Replace the app files in `apps/etherpad_nextcloud` with those of the
   release archive.
3. Run `php occ upgrade`, or start the update Nextcloud offers in the
   browser.

If Nextcloud has already disabled the app as incompatible, install a
compatible version and enable it with `php occ app:enable etherpad_nextcloud`
or on the Apps page; enabling runs its update. If the app was enabled only for
some groups, Nextcloud removed that limit when it disabled the app. Repeat
`--groups` for each group when enabling it with `occ`; enabled on the Apps
page, it is available to all users until "Limit to groups" is set again.

For deployment, copy the app to `apps/etherpad_nextcloud` and exclude development-only content such as `.git/`, `node_modules/`, `tests/`, `docs/`, `.phpunit.cache/`, and local temp files. Keep the built `js/` assets in the deployed app.

## Development Checks

Frontend source lives in `src/` and is built into `js/` with Vite.

```bash
npm test
npm run build
```

PHP checks:

```bash
composer install --no-interaction
composer test:phpunit
composer psalm
```

The end-to-end suite is described in [tests/e2e/README.md](tests/e2e/README.md),
the release flow in [docs/release-process.md](docs/release-process.md).

## Usage

### Create pads

- `+ New -> New pad`, then pick a template or the blank entry. The blank entry
  creates a protected pad; the **Public pad** tile creates a public one. The
  tile only appears when both pad types are enabled — with one switched off the
  blank entry already creates the only type on offer.
- The **Public pad from URL** tile in the same picker links a pad on another
  Etherpad server. The picker asks for the pad's address itself, so the file is
  linked as it is created. The tile appears while external pads are allowed in
  the admin settings.

An administrator can add **shared templates** under
`Settings -> Administration -> Pads`: upload a `.pad` file and it appears as a
tile for everyone the app is enabled for. Its content becomes the new pad and
placeholders such as `{{date}}` are resolved on creation. The pad type of the
template is used when that type is enabled; otherwise the pad is created with
the type that is available, which can turn a protected template into a public
pad.

Shared templates live in the instance's `appdata` directory, not in any user's
files. They are covered by a full backup of the data directory, but not by a
per-user export, and they have no file versioning or trash — uploading over an
existing name asks for confirmation because the previous file is gone for good.

### Open pads

- Click `.pad` file in Files app
- Nextcloud's own viewer opens it, against the MIME type this app registers a viewer handler for

### Share pads

- A `.pad` file shares like any Nextcloud file: with users and groups, by
  public link, and inside shared folders. Whoever may edit the file edits the
  pad. A read-only share shows a protected pad in this app's read-only view
  and a public pad in Etherpad's read-only view. A pad on another Etherpad
  server is public there, so a read-only share also shows its "Edit pad" link.
- Shared with another Nextcloud (a federated share), a pad stays with the
  server that shares it, which also syncs it. The receiving server shows it
  read-only: a public pad live where its external pad settings allow,
  otherwise as the file last saved it. For a public pad with a usable address
  on an Etherpad server other than this one's, users who may edit the file get
  an "Edit pad" button, which opens it in a new tab. What they write there
  reaches the file only while someone signed in to the sharing server who may
  edit it has the pad open there, as no sync runs in the background; until
  then, the receiving server shows the older content wherever it shows what
  the file saved. A protected pad can only be read there, and new pads on this
  server's Etherpad cannot be created in a federated folder. The app must be
  enabled on both servers.
- A copy made in a federated folder names the same pad as its original: its
  "Edit pad" edits the original's pad until the copy is opened on the sharing
  server and made a pad of its own there. Close a pad before you move its file
  into a federated folder: from there it no longer saves into the file, and
  what it has not saved by then stays in the pad only.

### Sync

- One-way sync only: content is copied from Etherpad into the `.pad` file snapshot.
- No automatic reverse sync from `.pad` file content back into Etherpad.
- Automatic while viewer is open (interval from admin settings) and on viewer hide / page unload.
- Backend endpoint `POST /api/v1/pads/sync/{fileId}` remains available for programmatic syncs.
- Every visible viewer sends a sync each interval, whether or not anyone types, so V viewers make V divided by the interval requests a second; the server paces the syncs of one pad's viewers, not their number. On an instance with thousands of viewers at once, raise the interval with their number, and run Nextcloud as its admin manual recommends under load: Redis for file locking, and a database that takes at least as many connections as PHP has workers. Measured figures: [docs/architecture.md](docs/architecture.md) ("Open viewers").

### Full-text search

- With Nextcloud's full-text search installed (`fulltextsearch`, `files_fulltextsearch` and a backend such as `fulltextsearch_elasticsearch`), `.pad` files are found by their content and not only by their name. No Etherpad-specific search configuration is required.
- Only the plain-text snapshot stored in the file is indexed, never the frontmatter, the pad id or the stored HTML, and Etherpad is not contacted. A pad becomes searchable with its first snapshot.

### Trash/Restore

- A `.pad` file moved to the Nextcloud trash keeps its pad; restored, it has the same pad back, with its history.
- Once the file is deleted for good - from the trash, past it, or with the account that owned it - a background job deletes the pad within minutes, and tries again while Etherpad is unavailable.
- A file restored without a pad - one Etherpad lost, or one trashed under 1.1.0-beta.1 - gets a new pad from the snapshot in the file.
- What each way of deleting a file does to its pad: [docs/deleting-pads.md](docs/deleting-pads.md).

## Troubleshooting

### `.pad` downloads instead of opening in viewer

- Check the Nextcloud version (`php occ status`): the Viewer of Nextcloud 32
  before 32.0.9 and 33 before 33.0.3 opens no `.pad` file
- Ensure app is enabled:
  - `php occ app:list | grep etherpad_nextcloud`
- Rebuild mimetype caches:
  - `php occ maintenance:mimetype:update-js`
  - `php occ maintenance:mimetype:update-db --repair-filecache`
- Give every `.pad` file the app's MIME type again. The app does that when
  it is enabled or updated, until a run that found the `.pad` mapping in
  `config/mimetypemapping.json` already in place has done it, and again
  where the mapping was missing. A file that came in untyped after that -
  through a web server without the mapping, or from a long-running process
  started before it was written - is typed by this, once that process has
  been restarted or has ended:
  - `php occ config:app:delete etherpad_nextcloud pad_files_mime_version`
  - `php occ maintenance:repair`. That command skips an app limited to
    groups; for one, run `php occ app:enable etherpad_nextcloud -g <group>`
    instead, with a `-g` for every group it is enabled for, as the list
    replaces the one before. It takes group IDs, which
    `php occ config:app:get etherpad_nextcloud enabled` lists; an ID it
    does not know is dropped without a word, and with none it knows, the
    app is enabled for everyone. It shows nothing of the repair: once
    `php occ config:app:get etherpad_nextcloud pad_files_mime_version`
    prints a value again, the repair has finished. Where it does not, run
    it again: `app:enable` shows none of the step's warnings, and
    `nextcloud.log` has only an error that stopped it, such as a mapping
    it could not write.

  With several web servers, every one needs the same mapping in its config
  directory: deploy it with the rest of the configuration, or run the
  second step on every web server with a config directory of its own. A
  web server that served files before it had the mapping left them
  untyped: once it has it, run both steps.
- Reload browser with hard refresh

### Wrong `.pad` icon (fallback/red icon)

- In the file list the icon comes from the app's preview provider; run `occ preview:cleanup` if an old one is cached
- Search results carry the app's icon through a listener; everywhere else without a preview it is the MIME alias, which resolves to an icon Nextcloud ships. Re-run the MIME maintenance commands above
- Confirm the app's MIME repair step completed without warnings

### `+ New` entries missing

- Hard refresh browser once
- Confirm Files app JS loaded without fatal errors in browser console

### Protected pad permission errors

- Verify Etherpad API key and Etherpad auth mode
- Run admin `Test Etherpad connection` in `Settings -> Administration -> Pads`

### Protected pads fail because of cookies / iframe auth

- First check the domain relationship: Nextcloud and Etherpad must share a
  parent domain, or run on the same host. `Test Etherpad connection` names both
  hostnames when they do not.
- Check Etherpad cookie settings:
  - shared parent domain: default `SameSite: "Lax"` is usually enough
  - across subdomains behind a proxy: `cookie.sameSite: "None"` and `trustProxy: true`
- HTTPS is required when using `SameSite=None`
- A shared parent that is a public suffix (`co.uk`, `github.io`) does not count:
  browsers reject it as a cookie domain

### Etherpad is blocked inside the Nextcloud viewer iframe

- Check response headers on the Etherpad side and in the reverse proxy
- Remove or relax conflicting `X-Frame-Options` rules
- Prefer a `Content-Security-Policy: frame-ancestors 'self' https://your-nextcloud.example` header that explicitly allows your Nextcloud origin

### iPhone / iOS Safari zooms when focusing the embedded editor

- Usually caused by small editor/form font sizes inside Etherpad, not by the outer Nextcloud shell
- For the default `colibris` skin, adjust `src/static/skins/colibris/pad.css`, for example in the mobile `@media (max-width: 768px)` section, and raise the effective pad/editor font size from `15px` to `16px`
- Test in a private Safari tab or after clearing website data because Etherpad CSS is cached aggressively

## Documentation

- Architecture: [docs/architecture.md](docs/architecture.md)
- When a pad is deleted: [docs/deleting-pads.md](docs/deleting-pads.md)
- Etherpad sessions, and when access ends: [docs/sessions.md](docs/sessions.md)
- API routes: [docs/api-reference.md](docs/api-reference.md)
- Etherpad integration details: [docs/etherpad-integration.md](docs/etherpad-integration.md)
- `.pad` format: [docs/pad-format.md](docs/pad-format.md)
- I18N: [docs/i18n.md](docs/i18n.md)
- UI icons: [docs/ui-icons.md](docs/ui-icons.md)
- Release process: [docs/release-process.md](docs/release-process.md)

## Translations

Translations are managed on [translatewiki.net](https://translatewiki.net/),
alongside Etherpad and its plugins. Please translate there rather than
opening pull requests against `l10n/`. Developers: see
[docs/i18n.md](docs/i18n.md) for how strings reach translators.

## License

- App code: AGPL-3.0-or-later (full text: [LICENSES/AGPL-3.0.txt](LICENSES/AGPL-3.0.txt))
- Etherpad logo assets in `img/etherpad-icon-*.svg`: Apache-2.0 (full text: [LICENSES/Apache-2.0.txt](LICENSES/Apache-2.0.txt))

## Acknowledgements

- Thanks to the Ownpad project for the groundwork, ideas, and lessons learned that inspired and shaped this plugin.
